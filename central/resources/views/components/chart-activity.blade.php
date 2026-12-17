{{--
    14-day activity as stacked columns, drawn server-side as SVG (no chart library, no inline style: CSP).
    Series in fixed categorical order (dataviz reference palette, validated): incoming = slot 1 (blue),
    notifications = slot 2 (orange), replies = slot 3 (aqua). Thin columns, 2 px surface gap between
    stacked segments, 4 px rounded top on the top segment only, recessive grid, one y axis.
    Hover: each day is one hit area (wider than the column) with a native <title> tooltip.
    Usage: <x-chart-activity :days="$stats['series']" />
--}}
@props(['days'])
@php
    $series = ['in' => 'Incoming', 'notification' => 'Notifications', 'reply' => 'Replies'];
    $W = 720; $H = 240; $padL = 36; $padR = 8; $padT = 12; $padB = 28;
    $plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
    $max = max(1, ...array_map(fn ($d) => $d['in'] + $d['notification'] + $d['reply'], $days));
    // A "nice" axis maximum and 4 ticks.
    $step = max(1, (int) ceil($max / 4));
    $mag = 10 ** max(0, strlen((string) $step) - 1);
    $step = (int) (ceil($step / $mag) * $mag);
    $axisMax = $step * 4;
    $n = count($days);
    $slot = $plotW / max(1, $n);
    $barW = min(28, $slot * 0.56);
    $y = fn (float $v) => $padT + $plotH - ($v / $axisMax) * $plotH;
    $roundTop = function (float $x, float $top, float $w, float $h, float $r): string {
        $r = min($r, $w / 2, $h);
        $b = $top + $h;
        return sprintf('M%.1f %.1fV%.1fQ%.1f %.1f %.1f %.1fH%.1fQ%.1f %.1f %.1f %.1fV%.1fZ',
            $x, $b, $top + $r, $x, $top, $x + $r, $top, $x + $w - $r, $x + $w, $top, $x + $w, $top + $r, $b);
    };
    $total = array_sum(array_map(fn ($d) => $d['in'] + $d['notification'] + $d['reply'], $days));
@endphp
<figure {{ $attributes->merge(['class' => 'chart']) }}>
    <div class="chart-legend" aria-hidden="true">
        @foreach ($series as $key => $label)
            <span class="legend-item"><span class="legend-swatch s-{{ $key }}"></span>{{ $label }}</span>
        @endforeach
    </div>
    <div class="chart-scroll">
        <svg class="chart-svg" viewBox="0 0 {{ $W }} {{ $H }}" role="img"
             aria-label="Messages per day for the last {{ $n }} days: {{ $total }} in total. A table with every value follows.">
            @for ($i = 0; $i <= 4; $i++)
                @php $v = $step * $i; @endphp
                <line class="chart-grid{{ $i === 0 ? ' is-base' : '' }}" x1="{{ $padL }}" x2="{{ $W - $padR }}" y1="{{ round($y($v), 1) }}" y2="{{ round($y($v), 1) }}" />
                <text class="chart-tick" x="{{ $padL - 6 }}" y="{{ round($y($v), 1) + 4 }}" text-anchor="end">{{ $v }}</text>
            @endfor
            @foreach ($days as $i => $d)
                @php
                    $cx = $padL + $slot * $i + $slot / 2;
                    $x = $cx - $barW / 2;
                    $acc = 0;
                    $segments = array_filter($series, fn ($label, $key) => $d[$key] > 0, ARRAY_FILTER_USE_BOTH);
                    $lastKey = array_key_last($segments);
                @endphp
                <g class="chart-col">
                    <title>{{ \Illuminate\Support\Carbon::parse($d['date'])->format('D j M') }}: {{ $d['in'] }} incoming, {{ $d['notification'] }} notifications, {{ $d['reply'] }} replies</title>
                    <rect class="chart-hit" x="{{ round($padL + $slot * $i, 1) }}" y="{{ $padT }}" width="{{ round($slot, 1) }}" height="{{ $plotH }}" />
                    @foreach ($segments as $key => $label)
                        @php
                            $h = ($d[$key] / $axisMax) * $plotH;
                            $top = $y($acc + $d[$key]);
                            $gap = $acc > 0 ? 2 : 0; // 2 px surface gap above the segment below
                            $acc += $d[$key];
                        @endphp
                        @if ($key === $lastKey)
                            <path class="s-{{ $key }}" d="{{ $roundTop($x, $top, $barW, max(0.5, $h - $gap), 4) }}" />
                        @else
                            <rect class="s-{{ $key }}" x="{{ round($x, 1) }}" y="{{ round($top, 1) }}" width="{{ round($barW, 1) }}" height="{{ round(max(0.5, $h - $gap), 1) }}" />
                        @endif
                    @endforeach
                    @if ($i % 2 === ($n - 1) % 2)
                        <text class="chart-tick" x="{{ round($cx, 1) }}" y="{{ $H - 8 }}" text-anchor="middle">{{ $d['label'] }}</text>
                    @endif
                </g>
            @endforeach
        </svg>
    </div>
    <details class="chart-table">
        <summary><x-icon name="table" /> Show as table</summary>
        <div class="table-wrap">
            <table class="grid">
                <thead><tr><th>Day</th>@foreach ($series as $label)<th class="num">{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach (array_reverse($days) as $d)
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($d['date'])->format('D j M') }}</td>
                        @foreach ($series as $key => $label)<td class="num">{{ $d[$key] }}</td>@endforeach</tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </details>
</figure>
