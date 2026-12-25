<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Contestant;
use App\Models\Criteria;
use App\Models\Event;
use App\Models\Score;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScoreService
{
    private function change(User $judge, Closure $callback): mixed
    {
        return DB::transaction(function () use ($judge, $callback) {
            abort_unless($judge->isJudge() && $judge->is_active && $judge->event_id, 403);
            $event = Event::whereKey($judge->event_id)->lockForUpdate()->firstOrFail();
            abort_if($event->is_archived || $event->status === 'completed', 423, 'This event is closed for scoring.');

            return $callback($event);
        }, 3);
    }

    public function save(User $judge, array $data, ?Score $original = null): Score
    {
        return $this->change($judge, function (Event $event) use ($judge, $data, $original) {
            $contestant = Contestant::where('event_id', $event->id)->findOrFail($data['contestant_id']);
            $criteria = Criteria::where('event_id', $event->id)->findOrFail($data['criteria_id']);
            if ($original) {
                abort_unless($original->judge_id == $judge->id, 403);
                if ($original->contestant_id != $contestant->id || $original->criteria_id != $criteria->id) {
                    throw ValidationException::withMessages(['score' => 'Edit the score for its original contestant and criterion.']);
                }
            }

            $score = Score::withTrashed()->where('judge_id', $judge->id)
                ->where('contestant_id', $contestant->id)->where('criteria_id', $criteria->id)
                ->lockForUpdate()->first();
            abort_if($score?->finalized_at, 423, 'This score has been finalized and cannot be edited.');
            $creating = ! $score || $score->trashed();
            if (! $score) {
                $score = new Score(['judge_id' => $judge->id]);
            }
            if ($score->trashed()) {
                $score->deleted_at = null;
            }
            $score->fill($data)->save();
            AuditLog::log($creating ? 'score_created' : 'score_update', 'Saved score for contestant "'.$contestant->name.'" criteria "'.$criteria->name.'"');

            return $score;
        });
    }

    public function finalizeAll(User $judge): array
    {
        return $this->change($judge, function (Event $event) use ($judge) {
            $contestantIds = Contestant::where('event_id', $event->id)->lockForUpdate()->pluck('id');
            $criteriaIds = Criteria::where('event_id', $event->id)->lockForUpdate()->pluck('id');
            $expectedScoreCount = $contestantIds->count() * $criteriaIds->count();
            if ($expectedScoreCount === 0) {
                throw ValidationException::withMessages([
                    'scores' => 'This event has no contestants or criteria to finalize.',
                ]);
            }

            $scores = Score::where('judge_id', $judge->id)
                ->whereIn('contestant_id', $contestantIds)
                ->whereIn('criteria_id', $criteriaIds)
                ->lockForUpdate()
                ->get();

            if ($scores->count() !== $expectedScoreCount) {
                throw ValidationException::withMessages([
                    'scores' => 'Save a score for every criterion for every contestant before finalizing.',
                ]);
            }

            $finalizedAt = now();
            $scoreIds = $scores->pluck('id');
            Score::whereIn('id', $scoreIds)->whereNull('finalized_at')->update([
                'finalized_at' => $finalizedAt,
                'updated_at' => $finalizedAt,
            ]);

            if ($scores->contains(fn (Score $score) => $score->finalized_at === null)) {
                AuditLog::log('all_scores_finalized', 'Judge finalized all scores for event "'.$event->name.'"');
            }

            return ['all_finalized' => $this->allContestantsFinalized($judge, $event)];
        });
    }

    public function delete(User $judge, Score $score): void
    {
        $this->change($judge, function (Event $event) use ($judge, $score) {
            $this->assertOwned($judge, $event, $score);
            abort_if($score->finalized_at, 423, 'This score has been finalized and cannot be deleted.');
            $score->delete();
            AuditLog::log('score_deleted', 'Deleted score '.$score->id);
        });
    }

    public function allContestantsFinalized(User $judge, Event $event): bool
    {
        $contestantIds = Contestant::where('event_id', $event->id)->pluck('id');
        $criteriaIds = Criteria::where('event_id', $event->id)->pluck('id');

        if ($contestantIds->isEmpty() || $criteriaIds->isEmpty()) {
            return false;
        }

        $expectedScores = $contestantIds->count() * $criteriaIds->count();
        $finalizedScores = Score::where('judge_id', $judge->id)
            ->whereIn('contestant_id', $contestantIds)
            ->whereIn('criteria_id', $criteriaIds)
            ->whereNotNull('finalized_at')
            ->count();

        return $finalizedScores === $expectedScores;
    }

    private function assertOwned(User $judge, Event $event, Score $score): void
    {
        $score->refresh();
        abort_unless($score->judge_id == $judge->id && $score->contestant?->event_id == $event->id && $score->criteria?->event_id == $event->id, 403);
    }
}
