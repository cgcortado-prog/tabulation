<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveScoreRequest;
use App\Models\Contestant;
use App\Models\Criteria;
use App\Models\Event;
use App\Models\JudgeFeedback;
use App\Models\Score;
use App\Services\ScoreService;
use Illuminate\Http\Request;

class ScoreController extends Controller
{
    public function index(Request $request)
    {
        $judge = $request->user();
        $eventId = $judge->event_id;
        $scores = Score::with(['contestant', 'criteria'])->where('judge_id', $judge->id)
            ->whereHas('contestant', fn ($q) => $q->where('event_id', $eventId))
            ->whereHas('criteria', fn ($q) => $q->where('event_id', $eventId))->get();
        $criterias = $eventId ? Criteria::where('event_id', $eventId)->get() : collect();
        $contestants = $eventId ? Contestant::where('event_id', $eventId)->orderBy('number')->get() : collect();
        $event = $judge->event;
        $feedback = $eventId
            ? JudgeFeedback::where('judge_id', $judge->id)->where('event_id', $eventId)->first()
            : null;
        $finalizedContestantIds = $scores->groupBy('contestant_id')
            ->filter(fn ($contestantScores) => $criterias->isNotEmpty()
                && $criterias->every(fn ($criteria) => $contestantScores->contains(
                    fn ($score) => $score->criteria_id === $criteria->id && $score->finalized_at !== null
                )))
            ->keys()
            ->all();
        $allContestantsFinalized = $contestants->isNotEmpty()
            && count($finalizedContestantIds) === $contestants->count();
        $allScoresSaved = $contestants->isNotEmpty()
            && $criterias->isNotEmpty()
            && $scores->count() === $contestants->count() * $criterias->count();
        $showFeedbackPrompt = $allContestantsFinalized && ! $feedback;

        return view('judge.scores.index', compact(
            'scores',
            'criterias',
            'contestants',
            'eventId',
            'event',
            'feedback',
            'finalizedContestantIds',
            'allContestantsFinalized',
            'allScoresSaved',
            'showFeedbackPrompt'
        ));
    }

    public function create(Request $request)
    {
        $eventId = $request->user()->event_id;
        $contestants = $eventId ? Contestant::where('event_id', $eventId)->get() : collect();
        $criterias = $eventId ? Criteria::where('event_id', $eventId)->get() : collect();
        $events = Event::whereKey($eventId)->where('is_archived', false)->get();

        return view('judge.scores.create', compact('contestants', 'criterias', 'events', 'eventId'));
    }

    public function store(SaveScoreRequest $request, ScoreService $service)
    {
        $score = $service->save($request->user(), $request->validated());
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Score saved successfully.', 'score' => $score]);
        }

        return redirect()->route('scores.index')->with('success', 'Score saved successfully.');
    }

    public function finalizeAll(Request $request, ScoreService $service)
    {
        $result = $service->finalizeAll($request->user());

        return response()->json([
            'success' => true,
            'message' => 'All contestant scores finalized.',
            ...$result,
        ]);
    }

    public function show(Request $request, Score $score)
    {
        $this->assertOwned($request, $score);

        return view('judge.scores.show', compact('score'));
    }

    public function edit(Request $request, Score $score)
    {
        $this->assertOwned($request, $score);
        abort_if($score->finalized_at, 423, 'This score has been finalized and cannot be edited.');
        $contestants = collect([$score->contestant]);
        $criterias = collect([$score->criteria]);

        return view('judge.scores.edit', compact('score', 'contestants', 'criterias'));
    }

    public function update(SaveScoreRequest $request, Score $score, ScoreService $service)
    {
        $service->save($request->user(), $request->validated(), $score);

        return redirect()->route('scores.index')->with('success', 'Score updated successfully.');
    }

    public function destroy(Request $request, Score $score, ScoreService $service)
    {
        $service->delete($request->user(), $score);

        return redirect()->route('scores.index')->with('success', 'Score deleted successfully.');
    }

    private function assertOwned(Request $request, Score $score): void
    {
        abort_unless($score->judge_id == $request->user()->id && $score->contestant?->event_id == $request->user()->event_id, 403);
    }
}
