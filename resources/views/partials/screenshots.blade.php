@php
    $groups = $screenshotGroups ?? null;

    if (! is_array($groups) && ! empty($screenshots)) {
        $groups = collect($screenshots)->map(fn (array $shot): array => [
            'test_case_id' => (string) ($shot['test_case_id'] ?? ''),
            'anchor_id' => ! empty($shot['test_case_id']) ? 'evidence-'.strtolower((string) $shot['test_case_id']) : '',
            'case_anchor_id' => ! empty($shot['test_case_id']) ? 'case-'.strtolower((string) $shot['test_case_id']) : '',
            'suite' => (string) ($shot['suite'] ?? ''),
            'test_case' => (string) ($shot['test_case'] ?? ''),
            'count' => 1,
            'screenshots' => [$shot],
        ])->all();
    }
@endphp
@if (! empty($groups))
    <div class="section-header">5. Browser Test Visual Evidence & Screenshot Gallery</div>
    @foreach ($groups as $group)
        @php
            $testCase = (string) ($group['test_case'] ?? '');
            $suite = (string) ($group['suite'] ?? '');
            $caseId = (string) ($group['test_case_id'] ?? '');
            $caseIdLower = strtolower($caseId);
            $shots = is_array($group['screenshots'] ?? null) ? $group['screenshots'] : [];
            $count = count($shots);
            $firstShot = $shots[0] ?? null;
            $firstKind = is_array($firstShot) ? (string) ($firstShot['kind'] ?? 'end_of_test') : 'end_of_test';
            $firstLabel = is_array($firstShot) ? (string) ($firstShot['label'] ?? 'Final Snapshot') : 'Final Snapshot';
            $isSimpleLegacySingle = $count === 1 && $firstKind === 'end_of_test' && $firstLabel === 'Final Snapshot';
        @endphp
        @if ($count > 0)
            <div class="screenshot-item @if($count === 1) screenshot-item-single @endif" @if($caseId !== '') id="evidence-{{ $caseIdLower }}" @endif>
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                    <div style="font-weight: 700; font-size: 12px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                        @if ($caseId !== '')
                            <code class="case-id">{{ $caseId }}</code>
                        @endif
                        <span>@if ($suite !== ''){{ $suite }} &rarr; @endif{{ $testCase }}</span>
                        @if ($count > 1)
                            <span class="badge badge-evidence">{{ $count }} Snapshots</span>
                        @endif
                    </div>
                    @if ($caseId !== '')
                        <a href="#case-{{ $caseIdLower }}" class="back-to-case" title="Return to test case in execution record">&uarr; Back to Case</a>
                    @endif
                </div>
                @if ($isSimpleLegacySingle && is_array($firstShot))
                    <div class="screenshot-meta">Visual snapshot evidence captured during browser execution</div>
                    <img src="{{ (string) ($firstShot['base64'] ?? '') }}" alt="{{ $testCase }}" class="screenshot-img" />
                @else
                    <div class="screenshot-meta">Chronological visual snapshot evidence captured during browser execution</div>
                    <div class="screenshot-steps">
                        @foreach ($shots as $idx => $shot)
                            @php
                                $stepNumber = (int) ($shot['step_number'] ?? ($idx + 1));
                                $kind = (string) ($shot['kind'] ?? 'mid_test');
                                $label = (string) ($shot['label'] ?? "Step {$stepNumber}");
                                $fileName = (string) ($shot['file_name'] ?? '');
                                $base64 = (string) ($shot['base64'] ?? '');
                                $stepAnchor = (string) ($shot['evidence_anchor'] ?? '');
                            @endphp
                            <div class="screenshot-step" @if($stepAnchor !== '') id="{{ $stepAnchor }}" @endif>
                                <div class="screenshot-step-header">
                                    <div class="screenshot-step-title">
                                        @if ($kind === 'end_of_test')
                                            <span class="badge badge-final">FINAL SNAPSHOT</span>
                                        @else
                                            <span class="badge badge-step">STEP {{ $stepNumber }}</span>
                                        @endif
                                        <span>{{ $label }}</span>
                                    </div>
                                    <code class="screenshot-step-file">{{ $fileName }}</code>
                                </div>
                                <img src="{{ $base64 }}" alt="{{ $testCase }} - {{ $label }}" class="screenshot-img" />
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    @endforeach
@endif
