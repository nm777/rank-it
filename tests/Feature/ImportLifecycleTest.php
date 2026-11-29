<?php

namespace Tests\Feature;

use App\Jobs\ImportMailbox;
use App\Jobs\IndexPassage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class ImportLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('import-staging');
        Http::preventStrayRequests();
        config(['inference.cap' => 10000000, 'inference.reserve' => 0, 'inference.jev_key' => 'fixture',
            'inference.jev_verified' => true, 'inference.provider' => 'self-hosted', 'inference.model' => 'local',
            'inference.endpoint' => 'http://local.test/embeddings', 'inference.key' => null, 'inference.dimensions' => 2,
            'inference.rate' => 0, 'inference.max_tokens' => 100, 'inference.answer.endpoint' => null,
            'inference.alternate' => ['provider' => 'external', 'model' => 'remote', 'dimensions' => 3,
                'endpoint' => 'https://external.test/embeddings', 'key' => 'fixture', 'rate' => 1, 'max_tokens' => 100]]);
    }

    private function upload(array $files): string
    {
        $uploads = [];
        foreach ($files as $name => $body) {
            $uploads[] = UploadedFile::fake()->createWithContent($name, $body);
        }

        return basename($this->post('/imports', ['files' => $uploads])->assertRedirect()->headers->get('Location'));
    }

    private function drain(): void
    {
        $this->artisan('queue:work database --stop-when-empty --sleep=0')->assertSuccessful();
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_import_batch_accepts_one_hundred_files_and_rejects_larger_uploads(): void
    {
        $this->actingAs(User::factory()->create());
        $files = [];
        for ($number = 1; $number <= 100; $number++) {
            $files["note-$number.txt"] = "Note $number";
        }
        $oversizedBatch = $files + ['extra.txt' => 'Extra note'];
        $uploads = [];
        foreach ($oversizedBatch as $name => $body) {
            $uploads[] = UploadedFile::fake()->createWithContent($name, $body);
        }

        $this->from('/imports')->post('/imports', ['files' => $uploads])
            ->assertRedirect('/imports')->assertSessionHasErrors('files');
        $this->assertDatabaseCount('mailbox_imports', 0);
        $this->assertSame([], Storage::disk('import-staging')->allFiles());

        $batch = $this->upload($files);

        $this->assertSame(100, DB::table('mailbox_imports')->where('batch_id', $batch)->count());
        $this->assertDatabaseCount('jobs', 100);
        $this->assertCount(100, Storage::disk('import-staging')->allFiles());
    }

    public function test_queue_shows_current_import_progress_and_keeps_files_private(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->getJson('/imports/queue')->assertUnauthorized();
        $this->actingAs($other);
        $this->upload(['private.txt' => 'Private note']);
        $this->actingAs($owner);
        $emptyIndexing = ['screening' => 0, 'embedding' => 0, 'indexed' => 0, 'skipped' => 0, 'blocked' => 0];
        $this->getJson('/imports/queue')->assertExactJson([
            'total' => 0, 'finished' => 0, 'indexing' => $emptyIndexing, 'latestBatch' => null, 'indexingRevision' => null,
        ]);
        $this->get('/imports/queue')->assertSee('No imports in the queue')->assertDontSee('private.txt');

        $batch = $this->upload(['finished.txt' => 'Finished note', 'processing.txt' => 'Processing note']);
        DB::table('mailbox_imports')->where('batch_id', $batch)->where('filename', 'finished.txt')
            ->update(['status' => 'Imported', 'imported' => 1]);
        DB::table('mailbox_imports')->where('batch_id', $batch)->where('filename', 'processing.txt')
            ->update(['status' => 'Processing']);
        $this->travel(1)->seconds();
        $latestBatch = $this->upload(['waiting.txt' => 'Waiting note']);

        $this->getJson('/imports/queue')->assertExactJson([
            'total' => 3, 'finished' => 1, 'indexing' => $emptyIndexing, 'latestBatch' => $latestBatch, 'indexingRevision' => null,
        ]);
        $this->get('/imports/queue')->assertSee('1 of 3 files processed')
            ->assertSee('finished.txt')->assertSee('processing.txt')->assertSee('waiting.txt')
            ->assertSee('Processing')->assertSee('Queued')->assertSee('1 imported')->assertDontSee('private.txt');
        $details = $this->getJson('/imports/queue?details=1')->assertOk()->json('details');
        $this->assertStringContainsString('waiting.txt', $details);
        $this->assertStringNotContainsString('private.txt', $details);

        config(['inference.cap' => 0]);
        $this->drain();

        $indexingRevision = DB::table('inference_work')->whereIn('passage_id', DB::table('mail_passage_sources')
            ->where('user_id', $owner->id)->select('id'))->max('id');
        $this->getJson('/imports/queue')->assertJson(['total' => 1, 'finished' => 1, 'indexing' => [
            'screening' => 2, 'embedding' => 0, 'indexed' => 0, 'skipped' => 0, 'blocked' => 0,
        ], 'latestBatch' => $latestBatch, 'indexingRevision' => $indexingRevision]);
        $this->get('/imports/queue')->assertSee('waiting.txt')->assertDontSee('finished.txt');
        DB::table('inference_work')->whereIn('passage_id', DB::table('mail_passage_sources')->where('user_id', $owner->id)
            ->where('wording', 'Processing note')->select('id'))->update(['stage' => 'skipped']);
        $latestWork = DB::table('inference_work')->whereIn('passage_id', DB::table('mail_passage_sources')->where('user_id', $owner->id)
            ->where('wording', 'Waiting note')->select('id'));
        $latestWork->update(['stage' => 'embed']);
        $this->getJson('/imports/queue')->assertJsonPath('indexing', [
            'screening' => 0, 'embedding' => 1, 'indexed' => 0, 'skipped' => 1, 'blocked' => 0,
        ]);
        $latestWork->update(['stage' => 'indexed']);
        $this->getJson('/imports/queue?details=1')->assertJsonPath('indexing', [
            'screening' => 0, 'embedding' => 0, 'indexed' => 1, 'skipped' => 1, 'blocked' => 0,
        ])->assertJsonPath('indexingRevision', $indexingRevision);
    }

    public function test_queue_distinguishes_interrupted_indexing_from_recent_requests(): void
    {
        $this->actingAs(User::factory()->create());
        $this->upload(['first.txt' => 'First passage', 'second.txt' => 'Second passage']);
        config(['inference.cap' => 0]);
        $this->drain();

        $workIds = DB::table('inference_work')->orderBy('id')->pluck('id');
        foreach ($workIds as $position => $workId) {
            $call = DB::table('inference_calls')->insertGetId([
                'purpose' => 'screen',
                'reserved' => 1,
                'created_at' => $position === 0 ? now()->subMinutes(3) : now(),
            ]);
            DB::table('inference_work')->where('id', $workId)->update(['call_id' => $call]);
        }

        $this->getJson('/imports/queue')->assertOk()
            ->assertJsonPath('indexing.screening', 1)
            ->assertJsonPath('indexing.blocked', 1);
        $this->get('/imports/queue')->assertOk()->assertSee('A search request did not finish');
    }

    public function test_batch_formats_retries_and_private_collection_controls(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($owner);
        $zip = new ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'word');
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Word fixture</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $email = "From: Example\nMessage-ID: <one@test>\nSubject: Fixture\n\nEmail fixture";
        $first = $this->upload(['one.eml' => $email, 'chat.txt' => "Ada: Hello\nKim: Hello", 'example.docx' => file_get_contents($path), 'other.bin' => 'unsupported']);
        unlink($path);
        $second = $this->upload(['copy.eml' => $email, 'note.md' => '# Markdown fixture']);
        config(['inference.cap' => 0]);
        $this->drain();
        $this->get("/imports/$first")->assertSee('other.bin')->assertSee('Could not import');
        foreach (['Email fixture', 'Kim: Hello', 'Word fixture', 'Markdown fixture'] as $text) {
            $this->post('/search', ['wording' => $text])->assertDontSee('No matching memories')->assertSee('#passage-');
        }
        $message = DB::table('mail_messages')->where('sender', 'Example')->sole()->id;
        $this->actingAs($other)->delete("/messages/$message")->assertNotFound();
        $this->delete("/imports/$first")->assertNotFound();
        $this->actingAs($owner)->delete("/imports/$first")->assertRedirect();
        $this->assertDatabaseCount('mail_messages', 2);
        $this->upload(['pending.eml' => $email]);
        $this->delete("/messages/$message")->assertRedirect();
        $this->drain();
        $this->post('/search', ['wording' => 'Email fixture'])->assertSee('No matching memories');
        $this->upload(['later.eml' => $email]);
        $this->drain();
        $this->delete("/imports/$second")->assertRedirect();
        $this->assertDatabaseCount('mail_messages', 1);
        $this->drain();
        $this->assertSame([], Storage::disk('import-staging')->allFiles());
    }

    public function test_document_import_makes_readable_files_searchable_and_reports_unreadable_files(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0]);
        $pdf = file_get_contents(base_path('tests/Fixtures/import.pdf'));
        $batch = $this->upload([
            'document.PDF' => $pdf,
            'broken.pdf' => '%PDF-1.4',
            'workbook.xlsx' => $this->workbook(IOFactory::WRITER_XLSX, 'Cedar'),
            'legacy.xls' => $this->workbook(IOFactory::WRITER_XLS, 'Maple'),
        ]);
        $this->drain();

        foreach (['document.PDF', 'workbook.xlsx', 'legacy.xls'] as $filename) {
            $this->assertDatabaseHas('mailbox_imports', ['batch_id' => $batch, 'filename' => $filename, 'status' => 'Imported']);
        }
        $this->assertDatabaseHas('mailbox_imports', ['batch_id' => $batch, 'filename' => 'broken.pdf', 'status' => 'Could not import', 'unreadable' => 1]);
        foreach (['Evergreen PDF fixture', 'Cedar delivery schedule', 'Maple delivery schedule'] as $wording) {
            $this->post('/search', ['wording' => $wording])->assertSee('#passage-');
        }
        $documents = $this->get(route('memories.browse'))->assertOk()->viewData('documents');
        $workbook = $documents->firstWhere('filename', 'workbook.xlsx');
        $this->get(route('passages.show', $workbook->passage_id))
            ->assertOk()->assertSee('class="document-reader document-spreadsheet"', false);
        $this->assertDatabaseHas('mail_passages', ['wording' => "Logistics\nCedar delivery schedule\t0"]);
        $this->assertDatabaseHas('mail_passages', ['wording' => "Logistics\nMaple delivery schedule\t0"]);
        $document = DB::table('mail_messages')->where('subject', 'document.PDF')->firstOrFail();
        $downloadUrl = route('documents.original', $document->id);
        $downloadLink = 'data-document-original download target="_blank" rel="noopener" href="'.$downloadUrl.'">Download original</a>';
        $this->post('/search', ['wording' => 'Evergreen PDF fixture'])->assertOk()->assertSee($downloadLink, false);
        $this->get(route('memories.browse', ['q' => 'document.PDF']))->assertOk()
            ->assertSee('data-open-original download target="_blank" rel="noopener" href="'.$downloadUrl.'">document.PDF</a>', false);
        $this->post('/input', ['wording' => 'Where is the Evergreen PDF fixture?', 'intent' => 'ask'])
            ->assertOk()->assertSee('Search results')->assertSee($downloadLink, false)
            ->assertSee('data-document-original-dialog', false)->assertSee('Share or Save to Files');
        $download = $this->get($downloadUrl)->assertDownload('document.PDF');
        $this->assertSame($pdf, $download->baseResponse->getFile()->getContent());
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $download->headers->get('Cache-Control'));
        $this->assertCount(3, Storage::disk('import-staging')->allFiles());
        $this->delete("/imports/$batch")->assertRedirect();
        $this->drain();
        $this->get(route('documents.original', $document->id))->assertNotFound();
        $this->assertSame([], Storage::disk('import-staging')->allFiles());
    }

    public function test_memories_lists_and_opens_owned_documents(): void
    {
        config(['inference.cap' => 0]);
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $this->actingAs($otherUser);
        $this->upload(['Private process.md' => 'Private checklist']);
        $this->actingAs($owner);
        $batch = $this->upload([
            'Onboarding process.MD' => "Prepare the laptop.\n\nReview the access checklist.",
            'Broken process.pdf' => '%PDF-1.4',
            'Process message.eml' => "From: Ada <ada@example.com>\r\nSubject: Email about onboarding\r\n\r\nEmail body",
        ]);
        $this->drain();

        $list = $this->get(route('memories.browse'))->assertOk()
            ->assertSee('Documents')
            ->assertSee('Onboarding process.MD')
            ->assertDontSee('Private process.md')
            ->assertDontSee('Broken process.pdf')
            ->assertDontSee('Process message.eml');
        $documentUrl = route('passages.show', $list->viewData('documents')->first()->passage_id);
        $list->assertSee('href="'.$documentUrl.'">Manage document</a>', false)
            ->assertDontSee('href="'.$documentUrl.'">Onboarding process.MD</a>', false);
        $this->get($documentUrl)->assertOk()
            ->assertSee('Review the access checklist.')
            ->assertSee('data-document-original download target="_blank"', false)
            ->assertSee('Delete document')
            ->assertDontSee('Unknown sender')
            ->assertDontSee('<mark', false);
        $this->get($documentUrl.'?start=12&length=6')->assertOk()
            ->assertSee('<mark id="evidence">laptop</mark>', false);

        foreach (['onboarding', 'ACCESS CHECKLIST'] as $search) {
            $this->get(route('memories.browse', ['q' => $search]))
                ->assertOk()->assertSee('Onboarding process.MD')->assertDontSee('No matching memories.');
        }
        $this->get(route('memories.browse', ['q' => 'unrelated']))
            ->assertOk()->assertDontSee('Onboarding process.MD')->assertSee('No matching memories.');
        $this->actingAs($otherUser)->get($documentUrl)->assertNotFound();
        $message = DB::table('mail_messages')->where('subject', 'Onboarding process.MD')->firstOrFail();
        $downloadUrl = route('documents.original', $message->id);
        $this->get($downloadUrl)->assertNotFound();
        $this->actingAs($owner)->delete(route('messages.delete', $message->id))->assertRedirect();
        $this->get($downloadUrl)->assertNotFound();
        $this->drain();
        Storage::disk('import-staging')->assertMissing("$owner->id/$batch");
    }

    public function test_reupload_restores_the_original_and_reuses_existing_passages(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0]);
        $filename = 'Checklist.md';
        $body = "First step\r\n\r\nSecond step";
        $oldBatch = $this->upload([$filename => $body]);
        $this->drain();
        $message = DB::table('mail_messages')->sole();
        $work = DB::table('inference_work')->orderBy('id')->pluck('id')->all();
        Storage::disk('import-staging')->delete("$owner->id/$oldBatch");
        $this->post('/search', ['wording' => 'First step'])->assertOk()->assertDontSee('Download original');
        $this->get(route('memories.browse'))->assertOk()
            ->assertSee('data-original-unavailable', false)->assertSee('#restore-original', false);

        $restoredBatch = $this->upload([$filename => $body]);
        $this->drain();

        $this->get(route('imports.show', $restoredBatch))->assertSee('Matched existing document');
        $this->assertDatabaseCount('mail_messages', 1);
        $this->assertSame($work, DB::table('inference_work')->orderBy('id')->pluck('id')->all());
        $this->assertCount(1, $this->get(route('memories.browse'))->viewData('documents'));
        $downloadUrl = route('documents.original', $message->id);
        $download = $this->get($downloadUrl)->assertDownload($filename);
        $this->assertSame($body, $download->baseResponse->getFile()->getContent());
        $this->delete(route('imports.remove', $oldBatch))->assertRedirect();
        $this->drain();
        $this->get($downloadUrl)->assertDownload($filename);

        $this->upload([$filename => $body]);
        $this->drain();
        $this->assertDatabaseCount('mail_messages', 1);
        $this->delete(route('imports.remove', $restoredBatch))->assertRedirect();
        $this->drain();
        $this->get($downloadUrl)->assertDownload($filename);
    }

    public function test_ambiguous_reupload_requires_choosing_an_existing_document(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0]);
        $filename = 'Checklist.md';
        $first = $this->upload([$filename => "First step\r\nSecond step"]);
        $second = $this->upload([$filename => "First step\nSecond step"]);
        $this->drain();
        $messages = DB::table('mail_messages')->orderBy('id')->pluck('id');
        $this->assertCount(2, $messages);
        Storage::disk('import-staging')->delete(["$owner->id/$first", "$owner->id/$second"]);

        $ambiguous = $this->upload([$filename => "First step\nSecond step"]);
        $this->drain();
        $this->get(route('imports.show', $ambiguous))->assertSee('Multiple matching documents');

        $restore = fn (string $contents) => $this->post(route('imports.store'), [
            'restore_message' => $messages->first(),
            'mailbox' => UploadedFile::fake()->createWithContent($filename, $contents),
        ])->assertRedirect()->headers->get('Location');
        $mismatch = $restore('Different wording');
        $this->drain();
        $this->get($mismatch)->assertSee('Original does not match');
        $restore("First step\nSecond step");
        $this->drain();
        $this->get(route('documents.original', $messages->first()))->assertDownload($filename);
        $this->get(route('documents.original', $messages->last()))->assertNotFound();
        $this->assertDatabaseCount('mail_messages', 2);
    }

    public function test_pdf_table_cells_keep_their_headers_in_results_and_can_be_reindexed_from_retained_files(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0, 'inference.rate' => 1]);
        $pdf = file_get_contents(base_path('tests/Fixtures/invoice-table.pdf'));
        $this->upload(['invoice.pdf' => $pdf]);
        $this->drain();

        $derived = DB::table('mail_passages')->whereNotNull('document_location');
        $price = 'Page 1 | Row: Copper fitting | Column: Unit price | Value: 12.50';
        $this->assertDatabaseHas('mail_passages', ['wording' => $price, 'document_location' => 'Page 1']);
        $this->assertSame(3, $derived->count());
        $this->post('/search', ['wording' => 'Copper fitting | Column: Unit price'])
            ->assertOk()->assertSee($price)->assertSee('Download original');
        $this->post('/input', ['wording' => 'What was the unit price for the copper fitting?', 'intent' => 'ask'])
            ->assertOk()->assertSee($price)->assertSee('Download original');

        $this->upload(['invoice.pdf' => $pdf]);
        $this->drain();
        $this->assertDatabaseCount('mail_messages', 1);
        $this->assertSame(3, $derived->count());

        $derived->delete();
        $this->artisan('documents:index-tables', ['owner' => $owner->id])->assertSuccessful();
        $this->drain();
        $this->assertSame(3, $derived->count());
    }

    public function test_spreadsheet_table_keeps_blank_cell_positions_and_formatted_date_headers(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0, 'inference.rate' => 1]);
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet()->setTitle('Dispatch');
        $sheet->setCellValue('B2', 'Job site');
        $sheet->setCellValue('C2', 46335);
        $sheet->setCellValue('D2', 46336);
        $sheet->getStyle('C2:D2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->setCellValue('B3', 'North yard');
        $sheet->setCellValue('D3', 'Jordan Lee');
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            IOFactory::createWriter($workbook, IOFactory::WRITER_XLSX)->save($path);
            $original = file_get_contents($path);
        } finally {
            unlink($path);
            $workbook->disconnectWorksheets();
        }
        $first = $this->upload(['dispatch.xlsx' => $original]);
        $this->drain();

        $this->assertDatabaseHas('mail_passages', [
            'wording' => 'Sheet Dispatch | Row: North yard | Column: 2026-11-10 | Value: Jordan Lee',
            'document_location' => 'Sheet Dispatch',
        ]);
        $this->assertSame(1, DB::table('mail_passages')->whereNotNull('document_location')->count());
        $memory = $owner->memories()->sole();
        $this->assertSame('2026-11-10', $memory->experience_date);
        $this->assertSame('Jordan Lee was scheduled at North yard on 2026-11-10.', $memory->wording);
        $sourceUrl = route('passages.show', $memory->document_passage_id);
        $this->get(route('memories.show', $memory))->assertOk()->assertSee($sourceUrl)->assertSee('Generated from');
        $this->post('/input', ['wording' => 'Where was Jordan Lee scheduled on 2026-11-10?', 'intent' => 'ask'])
            ->assertOk()->assertSee($memory->wording)->assertSee($sourceUrl)->assertSee('Download original');
        $this->get($sourceUrl)->assertOk()->assertSee('1 generated memory');

        // Simulate an older indexed document and backfill its generated memory.
        $memory->delete();
        DB::table('mail_passages')->where('id', $memory->document_passage_id)->update(['memory_generation_checked' => false]);
        $this->artisan('documents:index-tables', ['owner' => $owner->id])->assertSuccessful();
        $this->drain();
        $memory = $owner->memories()->sole();
        $second = $this->upload(['dispatch.xlsx' => $original]);
        $this->drain();
        $this->assertSame($memory->id, $owner->memories()->sole()->id);
        $this->post(route('passages.correct', $memory->document_passage_id), ['wording' => 'My correction'])->assertRedirect();
        $this->get(route('imports.show', $first))->assertOk()->assertSee('0 generated memories');
        $this->delete(route('imports.remove', $first))->assertRedirect();
        $this->assertNotNull($memory->fresh());
        $this->get(route('imports.show', $second))->assertOk()->assertSee('1 generated memory');
        $this->delete(route('imports.remove', $second))->assertRedirect();
        $this->drain();
        $this->assertNull($memory->fresh());
        $this->assertNull($owner->memories()->sole()->corrects_passage_id);
        Storage::disk('import-staging')->assertMissing(["$owner->id/$first", "$owner->id/$second"]);

        $third = $this->upload(['dispatch.xlsx' => $original]);
        $this->drain();
        $document = DB::table('mail_messages')->sole();
        $this->delete(route('messages.delete', $document->id))->assertRedirect();
        $this->drain();
        $this->assertSame('My correction', $owner->memories()->sole()->wording);
        Storage::disk('import-staging')->assertMissing("$owner->id/$third");
    }

    public function test_crossed_out_pdf_names_are_searchable_but_excluded_from_memories_even_after_a_refresh(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0, 'inference.rate' => 1]);
        $this->upload(['schedule.pdf' => file_get_contents(base_path('tests/Fixtures/strikethrough-schedule.pdf'))]);
        $this->drain();

        $formatted = 'Page 1 | Row: North yard | Column: 2026-11-11 | Value: [crossed out] Alex, Jordan';
        $passage = DB::table('mail_passages')->where('wording', $formatted)->sole();
        $memory = $owner->memories()->where('document_passage_id', $passage->id)->sole();
        $this->assertSame('Jordan was scheduled at North yard on 2026-11-11.', $memory->wording);
        $this->post('/search', ['wording' => '[crossed out] Alex'])->assertOk()->assertSee($formatted);

        DB::table('mail_passages')->where('id', $passage->id)->update(['wording' => str_replace('[crossed out] ', '', $formatted)]);
        $memory->update(['wording' => 'Alex, Jordan were scheduled at North yard on 2026-11-11.']);
        $this->artisan('documents:index-tables', ['owner' => $owner->id, '--refresh-formatting' => true])->assertSuccessful();
        $this->drain();

        $this->assertDatabaseHas('mail_passages', ['id' => $passage->id, 'wording' => $formatted]);
        $this->assertSame('Jordan was scheduled at North yard on 2026-11-11.', $memory->fresh()->wording);
        $this->assertSame(3, $owner->memories()->count());
    }

    public function test_crossed_out_spreadsheet_cells_and_individual_names_are_excluded_from_generated_memories(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        config(['inference.cap' => 0, 'inference.rate' => 1]);
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet();
        $mixed = new RichText;
        $mixed->createTextRun('Alex Smith')->getFont()->setStrikethrough(true);
        $mixed->createText(', Jordan Lee');
        $sheet->fromArray([
            ['Site', '2026-11-10', '2026-11-11'],
            ['North yard', 'Alex Smith', $mixed],
        ]);
        $sheet->getStyle('B2')->getFont()->setStrikethrough(true);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            IOFactory::createWriter($workbook, IOFactory::WRITER_XLSX)->save($path);
            $this->upload(['schedule.xlsx' => file_get_contents($path)]);
        } finally {
            unlink($path);
            $workbook->disconnectWorksheets();
        }
        $this->drain();

        $this->assertSame('Jordan Lee was scheduled at North yard on 2026-11-11.', $owner->memories()->sole()->wording);
        $this->assertDatabaseHas('mail_passages', ['wording' => 'Sheet Worksheet | Row: North yard | Column: 2026-11-10 | Value: [all crossed out] Alex Smith']);
    }

    private function workbook(string $format, string $label): string
    {
        $workbook = new Spreadsheet;
        $workbook->getActiveSheet()->setCellValue('A1', "$label inventory");
        $sheet = $workbook->createSheet()->setTitle('Logistics');
        $sheet->setCellValue('A1', "$label delivery schedule");
        $sheet->setCellValue('B1', 0);
        $path = tempnam(sys_get_temp_dir(), 'excel');

        try {
            IOFactory::createWriter($workbook, $format)->save($path);

            return file_get_contents($path);
        } finally {
            unlink($path);
            $workbook->disconnectWorksheets();
        }
    }

    public function test_invalid_excel_files_are_reported_as_unreadable(): void
    {
        $this->actingAs(User::factory()->create());
        $batch = $this->upload(['broken.xlsx' => 'invalid workbook', 'broken.xls' => 'invalid workbook']);

        $this->drain();

        foreach (['broken.xlsx', 'broken.xls'] as $filename) {
            $this->assertDatabaseHas('mailbox_imports', ['batch_id' => $batch, 'filename' => $filename,
                'status' => 'Could not import', 'unreadable' => 1]);
        }
        $this->assertDatabaseCount('mail_messages', 0);
    }

    public function test_batch_removal_commits_cleanup_for_each_file_and_retries_a_deletion_failure(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $batch = $this->upload(['first.txt' => 'First fixture', 'second.txt' => 'Second fixture']);
        $disk = Storage::disk('import-staging');
        $path = "$owner->id/$batch";
        rename($disk->path($path), $disk->path("$path.saved"));
        $disk->makeDirectory($path);

        $this->delete("/imports/$batch")->assertRedirect(route('imports.index'));

        $this->assertDatabaseMissing('mailbox_imports', ['batch_id' => $batch]);
        $this->assertDatabaseCount('jobs', 4);
        $this->drain();

        $this->assertDatabaseHas('jobs', ['attempts' => 1, 'reserved_at' => null]);
        $this->assertDatabaseCount('jobs', 1);
        $disk->assertExists([$path, "$path.saved"]);
        $this->assertSame(["$path.saved"], $disk->allFiles());

        $disk->deleteDirectory($path);
        rename($disk->path("$path.saved"), $disk->path($path));
        $this->travel(11)->seconds();
        $this->drain();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_rolling_back_batch_removal_keeps_staged_files_and_discards_cleanup_jobs(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $batch = $this->upload(['fixture.txt' => 'Fixture']);

        DB::beginTransaction();
        try {
            $this->delete("/imports/$batch")->assertRedirect(route('imports.index'));
            $this->assertDatabaseMissing('mailbox_imports', ['batch_id' => $batch]);
            $this->assertDatabaseCount('jobs', 2);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseHas('mailbox_imports', ['id' => $batch, 'status' => 'Queued']);
        $this->assertDatabaseCount('jobs', 1);
        Storage::disk('import-staging')->assertExists("$owner->id/$batch");
    }

    public function test_rechecks_promotion_and_late_context_are_scoped(): void
    {
        $accept = false;
        Http::fake(function (Request $request) use (&$accept) {
            if ($request->url() === 'http://local.test/embeddings') {
                return Http::response(['data' => [['embedding' => [1, 0]]], 'usage' => ['prompt_tokens' => 1]]);
            }
            $late = $request['state']['new_wording'] === 'Agreed.' && in_array('Cake rated 9/10.', $request['state']['context']);

            return Http::response(['answers' => ['remember' => ['noul' => $late || $accept ? 1 : 0]], 'usage' => ['input_tokens' => 1]]);
        });
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($owner);
        $batch = $this->upload(['first.txt' => 'Synthetic opinion']);
        $this->upload(['reply.eml' => "Message-ID: <reply@test>\nIn-Reply-To: <parent@test>\n\nAgreed.", 'second.txt' => 'Promote me']);
        $this->drain();
        $passage = DB::table('mail_passages')->where('wording', 'Promote me')->value('id');
        $this->get("/passages/$passage")->assertSee('Remember this');
        $this->actingAs($other)->post("/passages/$passage/promote")->assertNotFound();
        $this->actingAs($owner)->post("/passages/$passage/promote")->assertRedirect();
        $this->post("/passages/$passage/promote")->assertRedirect();
        $this->upload(['parent.eml' => "Message-ID: <parent@test>\n\nCake rated 9/10."]);
        $this->drain();
        $this->assertSame(2, DB::table('inference_work')->where('stage', 'indexed')->count());
        $accept = true;
        $this->artisan("inference:recheck $batch")->expectsOutput('1 pending, 0 rechecked, 0 newly qualifying.')->assertSuccessful();
        $this->drain();
        $this->artisan("inference:recheck $batch --status")->expectsOutput('0 pending, 1 rechecked, 1 newly qualifying.')->assertSuccessful();
        $this->get("/imports/$batch")->assertSee('Open newly qualifying passage');
        $this->actingAs($other)->get("/imports/$batch")->assertNotFound();
        $this->assertSame(1, DB::table('inference_work')->where('stage', 'skipped')->count());
    }

    public function test_parent_arriving_during_screening_requeues_reply_without_a_duplicate_call(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $this->upload(['reply.eml' => "Message-ID: <reply@test>\nIn-Reply-To: <parent@test>\n\nAgreed."]);
        $replyContexts = [];
        Http::fake([
            'https://api.typesafe.ai/v1/systemone' => function (Request $request) use ($owner, &$replyContexts) {
                if ($request['state']['new_wording'] !== 'Agreed.') {
                    return Http::response(['answers' => ['remember' => ['noul' => 0]], 'usage' => ['input_tokens' => 1]]);
                }
                $replyContexts[] = $request['state']['context'];
                if (count($replyContexts) === 1) {
                    $parent = $this->upload(['parent.eml' => "Message-ID: <parent@test>\n\nCake rated 9/10."]);
                    app()->call([new ImportMailbox($owner->id, $parent, 0), 'handle']);
                    $workId = DB::table('inference_work')->whereNotNull('call_id')->sole()->id;
                    app()->call([new IndexPassage($workId), 'handle']);
                }

                return Http::response(['answers' => ['remember' => ['noul' => count($replyContexts) === 1 ? 0 : 1]],
                    'usage' => ['input_tokens' => 1]]);
            },
            'http://local.test/embeddings' => Http::response(['data' => [['embedding' => [1, 0]]], 'usage' => ['prompt_tokens' => 1]]),
        ]);

        $this->drain();

        $this->assertSame([[], ['Cake rated 9/10.']], $replyContexts);
        $reply = DB::table('mail_passages')->where('wording', 'Agreed.')->sole();
        $this->assertDatabaseHas('inference_work', ['passage_id' => $reply->id, 'stage' => 'indexed',
            'context_changed' => false, 'call_id' => null]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_interrupted_completion_rolls_back_the_stage_and_queued_continuation(): void
    {
        $this->actingAs(User::factory()->create());
        $this->upload(['note.txt' => 'Keep this fixture']);
        config(['inference.cap' => 0]);
        $this->drain();
        config(['inference.cap' => 10000000]);
        $workId = DB::table('inference_work')->sole()->id;
        Http::fake([
            'https://api.typesafe.ai/v1/systemone' => Http::response(['answers' => ['remember' => ['noul' => 1]],
                'usage' => ['input_tokens' => 1]]),
            'http://local.test/embeddings' => Http::response(['data' => [['embedding' => [1, 0]]], 'usage' => ['prompt_tokens' => 1]]),
        ]);
        $interruption = new RuntimeException('Interrupted after enqueue');
        $interrupt = true;
        Event::listen(JobQueued::class, function (JobQueued $event) use ($interruption, &$interrupt) {
            if ($interrupt && $event->job instanceof IndexPassage) {
                $interrupt = false;
                throw $interruption;
            }
        });

        try {
            app()->call([new IndexPassage($workId), 'handle']);
            $this->fail('Expected the completion to be interrupted.');
        } catch (RuntimeException $error) {
            $this->assertSame($interruption, $error);
        }

        $callId = DB::table('inference_calls')->sole()->id;
        $this->assertDatabaseHas('inference_calls', ['id' => $callId, 'actual' => null]);
        $this->assertDatabaseHas('inference_work', ['id' => $workId, 'stage' => 'screen', 'call_id' => $callId]);
        $this->assertDatabaseCount('jobs', 0);
        $this->artisan('inference:resume')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);

        $this->artisan("inference:reconcile $callId 84")->assertSuccessful();
        $this->artisan('inference:resume')->assertSuccessful();
        $this->drain();

        $this->assertDatabaseHas('inference_work', ['id' => $workId, 'stage' => 'indexed', 'call_id' => null]);
        Http::assertSentCount(3);
    }

    public function test_partial_rebuild_resumes_before_switching_queries(): void
    {
        $external = [];
        Http::fake(function (Request $request) use (&$external) {
            if ($request->url() === 'https://api.typesafe.ai/v1/systemone') {
                return Http::response(['answers' => ['remember' => ['noul' => 1]], 'usage' => ['input_tokens' => 1]]);
            }
            if ($request->url() === 'https://external.test/embeddings') {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture'));
                $external[] = $request['input'];
                $vector = [0, 0, 1];
            } else {
                $this->assertSame('http://local.test/embeddings', $request->url());
                $vector = [1, 0];
            }

            return Http::response(['data' => [['embedding' => $vector]], 'usage' => ['prompt_tokens' => 1]]);
        });
        $this->actingAs(User::factory()->create());
        $this->upload(['first.txt' => 'First fixture', 'second.md' => 'Second fixture']);
        $this->drain();
        $spent = DB::table('inference_budget')->value('committed');
        config(['inference.cap' => $spent + 100]);
        $this->artisan('inference:rebuild alternate')->assertExitCode(1);
        $this->post('/input', ['intent' => 'ask', 'wording' => 'Unrelated?'])->assertSee('First fixture');
        $this->assertSame(['First fixture'], $external);
        config(['inference.cap' => 500]);
        $this->artisan('inference:rebuild alternate')->assertSuccessful();
        $this->artisan('inference:rebuild alternate')->assertSuccessful();
        $this->post('/input', ['intent' => 'ask', 'wording' => 'Unrelated?'])->assertSee('Second fixture');
        $this->assertSame(['First fixture', 'Second fixture', 'Unrelated?'], $external);
    }

    public function test_rebuild_replaces_incompatible_vectors_under_the_same_profile(): void
    {
        $requests = [];
        Http::fake([
            'https://api.typesafe.ai/v1/systemone' => Http::response([
                'answers' => ['remember' => ['noul' => 1]], 'usage' => ['input_tokens' => 1],
            ]),
            'http://local.test/embeddings' => function (Request $request) use (&$requests) {
                $requests[] = [$request['model'], $request['input']];

                return Http::response(['data' => [['embedding' => match ($request['model']) {
                    'local' => [1, 0],
                    'intermediate' => [0, 1],
                    'replacement' => [-1, 0],
                }]], 'usage' => ['prompt_tokens' => 1]]);
            },
        ]);
        $this->actingAs(User::factory()->create());
        $this->upload(['first.txt' => 'First fixture', 'second.md' => 'Second fixture']);
        $this->drain();
        $requests = [];
        $indexed = DB::table('inference_work')->where('stage', 'indexed')->orderBy('id');
        $original = $indexed->get(['embedding', 'configuration'])->toJson();
        $spent = DB::table('inference_budget')->value('committed');
        config(['inference.model' => 'intermediate', 'inference.rate' => 1, 'inference.cap' => $spent + 100]);

        $this->artisan('inference:rebuild default')->assertExitCode(1);
        $this->assertSame($original, $indexed->get(['embedding', 'configuration'])->toJson());
        $this->assertDatabaseCount('replacement_embeddings', 1);
        $this->assertSame([['intermediate', 'First fixture']], $requests);

        config(['inference.model' => 'replacement', 'inference.cap' => $spent + 500]);
        $this->artisan('inference:rebuild default')->assertSuccessful();
        $this->artisan('inference:rebuild default')->assertSuccessful();

        $this->assertSame([
            ['intermediate', 'First fixture'],
            ['replacement', 'First fixture'],
            ['replacement', 'Second fixture'],
        ], $requests);
        $this->assertSame(['[-1,0]', '[-1,0]'], $indexed->pluck('embedding')->all());
        $this->assertSame(['replacement', 'replacement'], $indexed->selectRaw("configuration->>'model' as model")->get()->pluck('model')->all());
        $this->assertDatabaseCount('replacement_embeddings', 0);
    }
}
