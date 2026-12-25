<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Contestant;
use App\Models\Criteria;
use App\Models\JudgeFeedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JudgeFeedbackTest extends TestCase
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
        $this->judge = User::factory()->create([
            'role' => 'judge',
            'event_id' => $this->event->id,
            'is_active' => true,
        ]);
        $this->contestant = Contestant::create([
            'event_id' => $this->event->id,
            'name' => 'Contestant',
            'number' => 1,
        ]);
        $this->criteria = Criteria::create([
            'event_id' => $this->event->id,
            'name' => 'Performance',
            'max_points' => 50,
        ]);
        $this->actingAs($this->judge);
    }

    private function finalizeScores(): void
    {
        $this->postJson(route('scores.store'), [
            'contestant_id' => $this->contestant->id,
            'criteria_id' => $this->criteria->id,
            'score' => 40,
        ])->assertOk();
        $this->postJson(route('scores.finalize'))
            ->assertOk()->assertJson(['all_finalized' => true]);
    }

    public function test_feedback_is_prompted_after_finalization_and_can_be_updated(): void
    {
        $this->get(route('scores.index'))->assertOk()->assertDontSee('id="feedbackModal"');
        $this->post(route('judge.feedback.store'), ['rating' => 4])
            ->assertStatus(422);

        $this->finalizeScores();
        $this->get(route('scores.index'))
            ->assertOk()
            ->assertSee('id="feedbackModal" class="modal active"', false)
            ->assertSee(route('judge.feedback.store'));

        $this->post(route('judge.feedback.store'), [
            'rating' => 4,
            'suggestion' => '  More time for judging  ',
        ])->assertRedirect(route('scores.index'));

        $feedback = JudgeFeedback::sole();
        $this->assertSame(4, $feedback->rating);
        $this->assertSame('More time for judging', $feedback->suggestion);

        $this->post(route('judge.feedback.store'), [
            'rating' => 5,
            'suggestion' => 'Everything went smoothly.',
        ])->assertRedirect(route('scores.index'));

        $this->assertDatabaseCount('judge_feedback', 1);
        $this->assertDatabaseHas('judge_feedback', [
            'judge_id' => $this->judge->id,
            'event_id' => $this->event->id,
            'rating' => 5,
            'suggestion' => 'Everything went smoothly.',
        ]);

        $this->get(route('scores.index'))
            ->assertDontSee('id="feedbackModal"');
    }

    public function test_judge_feedback_rating_is_validated(): void
    {
        $this->finalizeScores();
        $this->from(route('scores.index'))
            ->post(route('judge.feedback.store'), ['rating' => 6])
            ->assertRedirect(route('scores.index'))
            ->assertSessionHasErrors('rating');

        $this->assertDatabaseCount('judge_feedback', 0);
    }
}
