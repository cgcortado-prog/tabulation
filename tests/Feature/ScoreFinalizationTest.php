<?php

namespace Tests\Feature;

use App\Models\Contestant;
use App\Models\Criteria;
use App\Models\Event;
use App\Models\Score;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScoreFinalizationTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $judge;

    private array $contestants;

    private array $criteria;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->event = Event::create(['name' => 'Talent show', 'date' => '2026-12-04']);
        $this->judge = User::factory()->create(['role' => 'judge', 'event_id' => $this->event->id, 'is_active' => true]);
        $this->contestants = [
            Contestant::create(['event_id' => $this->event->id, 'name' => 'First', 'number' => 1]),
            Contestant::create(['event_id' => $this->event->id, 'name' => 'Second', 'number' => 2]),
        ];
        $this->criteria = [
            Criteria::create(['event_id' => $this->event->id, 'name' => 'Performance', 'max_points' => 50]),
            Criteria::create(['event_id' => $this->event->id, 'name' => 'Presentation', 'max_points' => 50]),
        ];
        $this->actingAs($this->judge);
    }

    private function saveScore(Contestant $contestant, Criteria $criteria, int $value = 40): Score
    {
        $this->postJson(route('scores.store'), [
            'contestant_id' => $contestant->id,
            'criteria_id' => $criteria->id,
            'score' => $value,
        ])->assertOk();

        return Score::where('judge_id', $this->judge->id)
            ->where('contestant_id', $contestant->id)
            ->where('criteria_id', $criteria->id)
            ->sole();
    }

    private function finalize(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('scores.finalize'));
    }

    public function test_global_finalization_requires_every_score_and_locks_them_for_that_judge(): void
    {
        $contestant = $this->contestants[0];
        $firstScore = $this->saveScore($contestant, $this->criteria[0]);

        $this->finalize()->assertUnprocessable()->assertJsonValidationErrors('scores');
        $this->assertNull($firstScore->fresh()->finalized_at);

        foreach ($this->contestants as $remainingContestant) {
            foreach ($this->criteria as $criteria) {
                if ($remainingContestant->is($contestant) && $criteria->is($this->criteria[0])) {
                    continue;
                }
                $this->saveScore($remainingContestant, $criteria);
            }
        }
        $this->finalize()->assertOk()->assertJson([
            'success' => true,
            'all_finalized' => true,
        ]);
        $this->assertSame(4, Score::whereNotNull('finalized_at')->count());

        $this->postJson(route('scores.store'), [
            'contestant_id' => $contestant->id,
            'criteria_id' => $this->criteria[0]->id,
            'score' => 45,
        ])->assertStatus(423);
        $this->putJson(route('scores.update', $firstScore), [
            'contestant_id' => $contestant->id,
            'criteria_id' => $this->criteria[0]->id,
            'score' => 45,
        ])->assertStatus(423);
        $this->delete(route('scores.destroy', $firstScore))->assertStatus(423);
        $this->assertSame('40.00', $firstScore->fresh()->score);
    }

    public function test_feedback_is_prompted_only_after_every_contestant_is_finalized(): void
    {
        foreach ($this->contestants as $contestant) {
            foreach ($this->criteria as $criteria) {
                $this->saveScore($contestant, $criteria);
            }
        }

        $this->get(route('scores.index'))
            ->assertOk()
            ->assertDontSee('id="feedbackModal"');

        $this->finalize()->assertOk()->assertJson(['all_finalized' => true]);
        $this->get(route('scores.index'))
            ->assertOk()
            ->assertSee('id="feedbackModal" class="modal active"', false)
            ->assertSee('How was your judging experience?');
    }

    public function test_judge_scoring_page_has_autosave_and_global_finalization_control(): void
    {
        $this->get(route('scores.index'))
            ->assertOk()
            ->assertSee('Finalize all scores')
            ->assertDontSee('Finalize scores for contestant')
            ->assertDontSee('>Save</button>', false)
            ->assertDontSee('Submit event feedback');
    }

    public function test_admin_score_reset_clears_finalization_for_rescoring(): void
    {
        $contestant = $this->contestants[0];
        $score = $this->saveScore($contestant, $this->criteria[0]);
        foreach ($this->contestants as $remainingContestant) {
            foreach ($this->criteria as $criteria) {
                if ($remainingContestant->is($contestant) && $criteria->is($this->criteria[0])) {
                    continue;
                }
                $this->saveScore($remainingContestant, $criteria);
            }
        }
        $this->finalize()->assertOk();

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->post(route('events.resetScores', $this->event))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('scores', ['id' => $score->id]);
        $this->assertDatabaseHas('scores', ['id' => $score->id, 'finalized_at' => null]);

        $this->actingAs($this->judge);
        $this->postJson(route('scores.store'), [
            'contestant_id' => $contestant->id,
            'criteria_id' => $this->criteria[0]->id,
            'score' => 45,
        ])->assertOk();
        $this->assertSame($score->id, Score::sole()->id);
    }
}
