<x-layout heading="Reworks" subheading="Tasks that were edited or redesigned after an approved case-change request">

    {{-- Summary chips --}}
    <div class="flex flex-wrap items-center gap-3 mb-5 text-sm">
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-100 text-slate-700">
            <span class="font-semibold tabular-nums">{{ $rows->count() }}</span> total
        </span>
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-100 text-amber-700">
            <span class="font-semibold tabular-nums">{{ $editCount }}</span> edit
        </span>
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-rose-100 text-rose-700">
            <span class="font-semibold tabular-nums">{{ $redesignCount }}</span> redesign
        </span>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-3 py-2 text-left">Project</th>
                    <th class="px-3 py-2 text-left">Original → Rework</th>
                    <th class="px-3 py-2 text-left">Scope</th>
                    <th class="px-3 py-2 text-left">Assignee</th>
                    <th class="px-3 py-2 text-left">Reason</th>
                    <th class="px-3 py-2 text-left">Requested / Approved</th>
                    <th class="px-3 py-2 text-left">When</th>
                    <th class="px-3 py-2 text-right" title="Rework client hours (K) = TSR base × case × priority">K</th>
                    <th class="px-3 py-2 text-right" title="Rework KPI Point — added on top of the original task's KPI">KPI</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $r)
                    <tr class="border-t border-slate-100 align-top">
                        <td class="px-3 py-2">
                            @if($r['project_id'])
                                <a href="{{ route('projects.detail', $r['project_id']) }}" class="font-medium text-indigo-600 hover:underline">{{ $r['project'] ?? '—' }}</a>
                            @else
                                <span class="font-medium">{{ $r['project'] ?? '—' }}</span>
                            @endif
                            <div class="text-[11px] text-slate-400">{{ $r['client'] ?? '—' }}</div>
                        </td>
                        <td class="px-3 py-2">
                            <div class="text-slate-700">{{ $r['original'] ?? '—' }}</div>
                            <div class="text-[11px] text-violet-600">↻ {{ $r['rework'] ?? '—' }}</div>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <span class="text-[11px] px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-600">{{ $r['from_case'] ?? 'Normal' }}</span>
                            <span class="text-slate-400">→</span>
                            <span @class([
                                'text-[11px] px-1.5 py-0.5 rounded-full font-medium',
                                'bg-amber-100 text-amber-700'  => $r['to_case'] === 'edit',
                                'bg-rose-100 text-rose-700'     => $r['to_case'] === 'redesign',
                            ])>{{ $r['to_case'] }}</span>
                        </td>
                        <td class="px-3 py-2 text-slate-600">{{ $r['assignee'] ?? '—' }}</td>
                        <td class="px-3 py-2 text-slate-500 max-w-xs">
                            <div class="line-clamp-2" title="{{ $r['reason'] }}">{{ $r['reason'] ?? '—' }}</div>
                            @if($r['review_note'])
                                <div class="text-[11px] text-slate-400 mt-0.5 line-clamp-1" title="{{ $r['review_note'] }}">note: {{ $r['review_note'] }}</div>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-[12px] text-slate-600 whitespace-nowrap">
                            <div>{{ $r['requester'] ?? '—' }}</div>
                            <div class="text-[11px] text-slate-400">✓ {{ $r['reviewer'] ?? '—' }}</div>
                        </td>
                        <td class="px-3 py-2 text-slate-500 tabular-nums whitespace-nowrap">{{ $r['reviewed_at'] ?? '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $r['rework_k'] !== null ? $r['rework_k'].'h' : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-medium text-violet-700">{{ $r['rework_kpi'] !== null ? $r['rework_kpi'] : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="py-12 text-center text-slate-400">
                            No reworks yet. When an admin/PM approves an <strong>edit</strong> or <strong>redesign</strong> request on
                            <a href="{{ route('approvals.page') }}" class="text-indigo-600 hover:underline">/approvals</a>, the spawned rework task shows here.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-layout>
