<?php

namespace App\Jobs;

use App\Imports\CellStrikethrough;
use App\Imports\DocumentMemories;
use App\Imports\DocumentOriginals;
use App\Imports\DocumentTablePassages;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IndexDocumentTables implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $owner, public string $file, public bool $refreshFormatting = false)
    {
        $this->onConnection('database')->beforeCommit();
    }

    public function handle(DocumentTablePassages $extractor, DocumentMemories $memories): void
    {
        $entry = DocumentOriginals::files($this->owner)->where('files.id', $this->file);
        $document = (clone $entry)->first(['files.id', 'files.filename', 'entries.message_id']);
        if ($document === null || ! DocumentOriginals::available($this->owner, $document)) {
            return;
        }

        $passages = DB::table('mail_passages')->where('message_id', $document->message_id);
        $alreadyExtracted = (clone $passages)->whereNotNull('document_location')->exists();
        if ($alreadyExtracted && empty($this->refreshFormatting)
            && ! (clone $passages)->whereNotNull('document_location')->where('memory_generation_checked', false)->exists()) {
            return;
        }
        $path = Storage::disk('import-staging')->path("$this->owner/$this->file");
        $derived = $extractor->extract($document->filename, $path);
        if ($derived === []) {
            return;
        }

        DB::transaction(function () use ($entry, $document, $passages, $derived, $memories): void {
            $owner = User::query()->lockForUpdate()->find($this->owner);
            if ($owner === null || ! $entry->where('entries.message_id', $document->message_id)->exists()) {
                return;
            }

            $existing = (clone $passages)->whereNotNull('document_location')->get();
            $changed = [];
            if ($existing->isEmpty()) {
                $ordinal = (int) $passages->max('ordinal');
                foreach ($derived as $passage) {
                    $id = DB::table('mail_passages')->insertGetId($passage + [
                        'message_id' => $document->message_id,
                        'ordinal' => ++$ordinal,
                    ]);
                    IndexPassage::enqueue(['passage_id' => $id, 'ratings_processed' => true], 'embed');
                }
            } else {
                $extracted = collect($derived)->groupBy(fn (array $passage): string => CellStrikethrough::plain($passage['wording']));
                foreach ($existing as $passage) {
                    $wording = CellStrikethrough::plain($passage->wording);
                    $matches = $extracted->get($wording)?->pluck('wording')->unique();
                    $formatted = $matches?->count() === 1 ? $matches->first() : str_replace(' | Value: ', ' | Value: '.CellStrikethrough::UNCERTAIN, $wording);
                    if ($formatted === $passage->wording) {
                        continue;
                    }
                    DB::table('mail_passages')->where('id', $passage->id)->update(['wording' => $formatted]);
                    DB::table('inference_work')->where('passage_id', $passage->id)->delete();
                    IndexPassage::enqueue(['passage_id' => $passage->id, 'ratings_processed' => true], 'embed');
                    $changed[] = $passage->id;
                }
            }
            $memories->generate($owner, $document->message_id, $changed);
        });
    }
}
