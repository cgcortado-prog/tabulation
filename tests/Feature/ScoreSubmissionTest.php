<?php

namespace Tests\Feature;

use App\Models\Contestant;
use App\Models\Criteria;
use App\Models\Event;
use App\Models\Score;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScoreSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $judge;

    private Contestant $contestant;

    private Criteria $criteria;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->event = Event::create(['name' => 'Talent show', 'date' => '2026-12-04']);
        $this->judge = User::factory()->create(['role' => 'judge', 'event_id' => $this->event->id, 'is_active' => true]);
        $this->contestant = Contestant::create([
            'event_id' => $this->event->id, 'name' => 'Contestant', 'number' => 1,
        ]);
        $this->criteria = Criteria::create([
            'event_id' => $this->event->id, 'name' => 'Performance', 'max_points' => 50,
        ]);
        $this->actingAs($this->judge);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'contestant_id' => $this->contestant->id,
            'criteria_id' => $this->criteria->id,
            'score' => 40,
            'remarks' => 'Good performance',
        ], $overrides);
    }

    private function score(array $overrides = []): Score
    {
        return Score::create($this->payload(array_merge(['judge_id' => $this->judge->id], $overrides)));
    }

    public function test_autosave_creates_and_updates_the_same_score(): void
    {
        $this->postJson(route('scores.store'), $this->payload())->assertOk()->assertJson(['success' => true]);
        $this->postJson(route('scores.store'), $this->payload(['score' => 45]))->assertOk();

        $this->assertDatabaseCount('scores', 1);
        $this->assertDatabaseHas('scores', ['judge_id' => $this->judge->id, 'score' => 45]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'score_created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'score_update']);
    }

    public function test_foreign_criteria_are_rejected_for_create_and_update(): void
    {
        $otherEvent = Event::create(['name' => 'Other show', 'date' => '2026-12-04']);
        $otherCriteria = Criteria::create(['event_id' => $otherEvent->id, 'name' => 'Other criteria']);
        $score = $this->score();

        $payload = $this->payload(['criteria_id' => $otherCriteria->id]);
        $this->postJson(route('scores.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('criteria_id');
        $this->putJson(route('scores.update', $score), $payload)->assertUnprocessable()->assertJsonValidationErrors('criteria_id');
        $this->assertEquals($this->criteria->id, $score->fresh()->criteria_id);
        $this->assertDatabaseCount('scores', 1);
    }

    public function test_foreign_and_deleted_contestants_are_rejected(): void
    {
        $otherEvent = Event::create(['name' => 'Other show', 'date' => '2026-12-04']);
        $otherContestant = Contestant::create(['event_id' => $otherEvent->id, 'name' => 'Other', 'number' => 1]);
        $this->postJson(route('scores.store'), $this->payload(['contestant_id' => $otherContestant->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('contestant_id');

        $this->contestant->delete();
        $this->postJson(route('scores.store'), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('contestant_id');
        $this->assertDatabaseCount('scores', 0);
    }

    public function test_unassigned_judges_cannot_submit_scores(): void
    {
        $this->judge->update(['event_id' => null]);
        $this->postJson(route('scores.store'), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('scores', 0);
    }

    public function test_score_must_be_within_the_criteria_limits(): void
    {
        foreach ([-1, 51, 'invalid', null] as $value) {
            $this->postJson(route('scores.store'), $this->payload(['score' => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors('score');
        }

        foreach ([0, 50] as $value) {
            $this->postJson(route('scores.store'), $this->payload(['score' => $value]))->assertOk();
            $this->assertDatabaseHas('scores', ['score' => $value]);
        }
    }

    public function test_malformed_criteria_input_returns_validation_errors(): void
    {
        $this->postJson(route('scores.store'), $this->payload(['criteria_id' => [1, 2]]))
            ->assertUnprocessable()->assertJsonValidationErrors('criteria_id');
    }

    public function test_submissions_cannot_set_ownership_or_lock_fields(): void
    {
        $otherJudge = User::factory()->create(['role' => 'judge', 'event_id' => $this->event->id]);
        $payload = $this->payload([
            'judge_id' => $otherJudge->id, 'is_locked' => true, 'locked_at' => now()->toDateTimeString(),
        ]);
        $this->postJson(route('scores.store'), $payload)->assertOk();
        $score = Score::sole();
        $this->assertEquals($this->judge->id, $score->judge_id);
        $this->assertFalse((bool) $score->is_locked);
        $this->assertNull($score->locked_at);

        $this->putJson(route('scores.update', $score), $payload)->assertRedirect(route('scores.index'));
        $score->refresh();
        $this->assertEquals($this->judge->id, $score->judge_id);
        $this->assertFalse((bool) $score->is_locked);
        $this->assertNull($score->locked_at);
    }

    public function test_previously_locked_scores_remain_editable(): void
    {
        $score = $this->score();
        $score->forceFill(['is_locked' => true, 'locked_at' => now()])->save();

        $this->postJson(route('scores.store'), $this->payload(['score' => 45]))
            ->assertOk()->assertJson(['success' => true]);
        $this->assertEquals(45, $score->fresh()->score);
    }

    public function test_global_finalization_requires_scores_and_old_lock_endpoints_are_removed(): void
    {
        $this->postJson('/scores/finalize')->assertUnprocessable()->assertJsonValidationErrors('scores');

        foreach ([
            '/scores/1/lock',
            '/scores/1/unlock',
            '/tabulation/lock',
            '/tabulation/unlock',
        ] as $path) {
            $this->postJson($path)->assertNotFound();
        }
    }

    public function test_create_form_ignores_requested_event_and_uses_judges_assignment(): void
    {
        $this->get(route('scores.create', ['event_id' => 999]))->assertOk()
            ->assertViewHas('eventId', $this->event->id)
            ->assertViewHas('events', fn ($events) => $events->modelKeys() === [$this->event->id])
            ->assertViewHas('contestants', fn ($contestants) => $contestants->modelKeys() === [$this->contestant->id])
            ->assertViewHas('criterias', fn ($criteria) => $criteria->modelKeys() === [$this->criteria->id]);
    }
}
