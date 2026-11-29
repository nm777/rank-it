<?php

namespace App\Imports;

use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

class DocumentMemories
{
    /** @param list<int> $changedPassages */
    public function generate(User $owner, int $message, array $changedPassages = []): void
    {
        $passages = DB::table('mail_passages')->where('message_id', $message)->whereNotNull('document_location')->get();
        $assignments = [];
        $knownWorkers = [];

        foreach ($passages as $passage) {
            $assignment = $this->assignment($passage->wording);
            if ($assignment === null) {
                continue;
            }
            $assignments[$passage->id] = $assignment;
            foreach ($assignment['names'] as $worker) {
                if (count($assignment['names']) > 1 || str_contains($worker, ' ')) {
                    $knownWorkers[$worker] = true;
                }
            }
        }

        foreach ($passages as $passage) {
            $changed = in_array($passage->id, $changedPassages, true);
            if ($passage->memory_generation_checked && ! $changed) {
                continue;
            }
            $memory = $changed ? $owner->memories()->where('document_passage_id', $passage->id)->first() : null;
            if ($passage->memory_generation_checked && $memory === null) {
                continue;
            }
            $assignment = $assignments[$passage->id] ?? null;
            if ($assignment !== null && $assignment['workers'] !== [] && array_diff($assignment['workers'], array_keys($knownWorkers)) === []) {
                $workers = $assignment['workers'];
                $verb = count($workers) === 1 ? 'was' : 'were';
                $memory ??= $owner->memories()->make();
                $memory->fill([
                    'wording' => implode(', ', $workers)." $verb scheduled at ".$assignment['site'].' on '.$assignment['date'].'.',
                    'experience_date' => $assignment['date'],
                ]);
                $memory->document_passage_id = $passage->id;
                $memory->save();
                if ($changed && $memory->wasChanged('wording')) {
                    DB::table('inference_work')->where('memory_id', $memory->id)->delete();
                    DB::table('ratings')->where('memory_id', $memory->id)->delete();
                }
            } else {
                $memory?->delete();
            }
        }

        DB::table('mail_passages')->where('message_id', $message)->whereNotNull('document_location')
            ->where('memory_generation_checked', false)->update(['memory_generation_checked' => true]);
    }

    /** @return array{site: string, date: string, names: list<string>, workers: list<string>}|null */
    private function assignment(string $wording): ?array
    {
        if (! preg_match('/\A[^|]+\| Row: ([^|]+) \| Column: ([^|]+) \| Value: ([^|]+)\z/u', $wording, $parts)) {
            return null;
        }
        if (str_contains($wording, CellStrikethrough::UNCERTAIN)
            || CellStrikethrough::plain($parts[1].$parts[2]) !== $parts[1].$parts[2]) {
            return null;
        }

        $header = preg_replace('/\A(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+/i', '', trim($parts[2]));
        $format = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $header) ? 'Y-m-d' : 'F j, Y';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $header);
        if (! $date || strcasecmp($date->format($format), $header) !== 0) {
            return null;
        }

        $site = trim(preg_replace('/\b(?:gar(?:age)?\s+)?code\s*[:#].*\z/iu', '', $parts[1]));
        $values = preg_split('/\s*,\s*|\s+and\s+/u', trim(str_replace(CellStrikethrough::ALL_CROSSED_OUT, '', $parts[3])));
        if ($site === '' || preg_match('/\A(?:off|misc\.?|notes?|goals?)\z/i', $site)
            || count($values) > 8) {
            return null;
        }
        $names = $workers = [];
        foreach ($values as $value) {
            $worker = trim(CellStrikethrough::plain($value));
            if (! preg_match('/\A\p{Lu}\p{Ll}+(?:[-’\x27 ]\p{Lu}\p{Ll}+){0,2}\z/u', $worker)) {
                return null;
            }
            $names[] = $worker;
            if (! str_contains($value, CellStrikethrough::CROSSED_OUT) && ! str_contains($parts[3], CellStrikethrough::ALL_CROSSED_OUT)) {
                $workers[] = $worker;
            }
        }

        return ['site' => $site, 'date' => $date->format('Y-m-d'), 'names' => array_values(array_unique($names)), 'workers' => array_values(array_unique($workers))];
    }
}
