@extends('layout')
@section('title', 'AI usage')
@section('content')
@include('profile-tabs')
@if ($callCount)
    @php
        $formatCost = fn ($cost) => '$'.number_format($cost / 1_000_000_000, $cost >= 10_000_000 || $cost == 0 ? 2 : 9);
        $categories = ['questions' => 'Questions', 'indexing' => 'Background indexing'];
        if ($activity->has('other')) {
            $categories['other'] = 'Other';
        }
        $activityLabels = [
            'answer' => 'Question processing',
            'intent' => 'Question interpretation',
            'screen' => 'Content screening',
            'embed' => 'Search indexing',
            'rebuild' => 'Search index rebuild',
        ];
    @endphp
    <p>Estimated total cost <strong>{{ $formatCost($totalCost) }} USD</strong></p>
    <p>{{ number_format($callCount) }} recorded AI {{ Str::plural('call', $callCount) }}</p>

    <section aria-labelledby="usage-by-activity">
        <h2 id="usage-by-activity">Usage by activity</h2>
        <table class="usage-table" aria-labelledby="usage-by-activity">
            <thead>
                <tr><th scope="col">Activity</th><th scope="col">Calls</th><th scope="col">Est. cost (USD)</th></tr>
            </thead>
            <tbody>
                @foreach ($categories as $category => $label)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td>{{ number_format($activity->get($category)->calls ?? 0) }}</td>
                        <td>{{ $formatCost($activity->get($category)->cost ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>

    <section aria-labelledby="weekly-usage">
        <h2 id="weekly-usage">Last 30 days</h2>
        <div class="usage-table-scroll" tabindex="0" role="region" aria-labelledby="weekly-usage">
            <table class="usage-table">
                <caption>Estimated weekly cost (USD)</caption>
                <thead>
                    <tr>
                        <th scope="col">Dates (UTC)</th>
                        @foreach ($categories as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($weeks as $week)
                        <tr>
                            <th scope="row">{{ $week['from'] }}@if ($week['from'] !== $week['to']) – {{ $week['to'] }}@endif</th>
                            @foreach ($categories as $category => $label)
                                <td>{{ $formatCost($week['costs']->get($category, 0)) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section aria-labelledby="recent-usage">
        <h2 id="recent-usage">Recent AI activity</h2>
        <div class="usage-table-scroll" tabindex="0" role="region" aria-labelledby="recent-usage">
            <table class="usage-table" aria-labelledby="recent-usage">
                <thead>
                    <tr>
                        <th scope="col">Date (UTC)</th>
                        <th scope="col">Activity</th>
                        <th scope="col">Input tokens</th>
                        <th scope="col">Est. cost (USD)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($recentCalls as $call)
                        <tr>
                            <td><time datetime="{{ $call->created_at->toIso8601String() }}">{{ $call->created_at->format('M j, Y') }}</time></td>
                            <td>{{ $activityLabels[$call->purpose] ?? 'Other' }}</td>
                            <td>{{ $call->input_tokens === null ? '—' : number_format($call->input_tokens) }}</td>
                            <td>{{ $formatCost($call->actual) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@else
    <p>No AI usage recorded for your account yet.</p>
@endif
@endsection
