<section wire:poll.5s.visible class="card event-progress" id="event-progress-{{ $eventId }}">
    <div class="progress-heading"><div><h2>Judging progress</h2><p class="text-muted">Updates every 5 seconds · {{ $progress['submitted'] }} of {{ $progress['expected'] }} scores saved</p></div></div>
    <p wire:offline class="alert alert-warning" style="display:none;">Connection lost. This progress may be outdated.</p>
    <div class="table-responsive">
        <table>
            <caption class="sr-only">Score submission progress for each judge</caption>
            <thead><tr><th>Judge</th><th>Saved</th><th>Missing</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($progress['judges'] as $row)
                <tr wire:key="judge-{{ $row['judge']->id }}" data-judge-id="{{ $row['judge']->id }}">
                    <td><strong>{{ $row['judge']->name }}</strong><br><progress value="{{ $row['submitted'] }}" max="{{ max(1, $row['expected']) }}" aria-label="{{ $row['judge']->name }} score progress"></progress></td>
                    <td data-progress-saved>{{ $row['submitted'] }} / {{ $row['expected'] }}</td>
                    <td>{{ $row['missing'] }}</td>
                    <td>{{ $row['expected'] > 0 && $row['missing'] === 0 ? 'Complete' : 'Scoring' }}</td>
                </tr>
            @empty
                <tr><td colspan="4">Assign judges and add contestants and criteria to begin.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
