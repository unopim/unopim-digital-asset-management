@inject('damDashboardStats', 'Webkul\DAM\Helpers\DashboardStats')

@if (bouncer()->hasPermission('dam'))
    @php
        $damStats  = $damDashboardStats->all();
        $damTypes  = $damStats['types'];
        $damHealth = $damStats['health'];
        $damTotal  = $damStats['totals']['assets'];

        $damPimEnabled = dam_pim_enabled()
            && (
                ! class_exists(\Webkul\Core\Platform\ModuleGate::class)
                || app(\Webkul\Core\Platform\ModuleGate::class)->enabled(\Webkul\Core\Platform\Module::Pim)
            );

        $damTypeMeta = [
            'image'    => ['label' => trans('dam::app.dashboard.types.image'),    'color' => 'var(--chart-1)'],
            'video'    => ['label' => trans('dam::app.dashboard.types.video'),    'color' => 'var(--chart-2)'],
            'audio'    => ['label' => trans('dam::app.dashboard.types.audio'),    'color' => 'var(--chart-3)'],
            'document' => ['label' => trans('dam::app.dashboard.types.document'), 'color' => 'var(--chart-4)'],
        ];

        $damSlices = $damDashboardStats->typeSlices($damTypes, $damTotal);

        $damUsedPercent = $damTotal > 0 ? max(0, min(100, (int) round($damHealth['linked'] / $damTotal * 100))) : 0;

        $damHealthTiles = array_filter([
            $damPimEnabled ? [
                'label'  => trans('dam::app.dashboard.health.unused'),
                'count'  => $damHealth['unused'],
                'status' => $damHealth['unused'] > 0 ? trans('dam::app.dashboard.health.unused-detail') : trans('dam::app.dashboard.health.unused-none'),
                'color'  => $damHealth['unused'] > 0 ? 'var(--chart-warning)' : 'var(--chart-success)',
            ] : null,
            [
                'label'  => trans('dam::app.dashboard.health.untagged'),
                'count'  => $damHealth['untagged'],
                'status' => $damHealth['untagged'] > 0 ? trans('dam::app.dashboard.health.untagged-detail') : trans('dam::app.dashboard.health.untagged-none'),
                'color'  => $damHealth['untagged'] > 0 ? 'var(--chart-warning)' : 'var(--chart-success)',
            ],
            [
                'label'  => trans('dam::app.dashboard.health.active-shares'),
                'count'  => $damHealth['active_shares'],
                'status' => $damHealth['active_shares'] > 0 ? trans('dam::app.dashboard.health.active-shares-detail') : trans('dam::app.dashboard.health.active-shares-none'),
                'color'  => $damHealth['active_shares'] > 0 ? 'var(--chart-2)' : 'var(--chart-muted)',
            ],
        ]);
    @endphp

    <div class="flex items-center justify-between gap-3 mt-4 mb-4">
        <p class="text-base text-zinc-800 dark:text-slate-50 font-bold">
            @lang('dam::app.dashboard.asset-analytics')
        </p>
    </div>

    <div class="flex items-stretch gap-4 max-xl:flex-wrap mb-8">
        <div class="flex flex-col flex-1 min-w-[300px] p-4 bg-white dark:bg-cherry-900 rounded-lg box-shadow">
            <p class="text-sm font-semibold text-zinc-800 dark:text-slate-50 mb-4">
                @lang('dam::app.dashboard.assets-by-type')
            </p>

            <v-dam-asset-types v-slot="{ active, position, show, hide }">
                <div class="flex items-center gap-6 max-sm:flex-wrap">
                    <div class="relative flex shrink-0 w-40 aspect-square p-6">
                        <svg
                            class="absolute inset-0 w-full h-full"
                            viewBox="0 0 160 160"
                            fill="none"
                            stroke-width="24"
                            role="img"
                            aria-label="@lang('dam::app.dashboard.assets-by-type')"
                        >
                            @forelse ($damSlices as $slice)
                                <path
                                    d="{{ $slice['path'] }}"
                                    class="transition-opacity"
                                    style="stroke: {{ $damTypeMeta[$slice['type']]['color'] }}; pointer-events: stroke;"
                                    data-asset-type="{{ $slice['type'] }}"
                                    :class="{ 'opacity-40': active && active !== '{{ $slice['type'] }}' }"
                                    @mousemove="show('{{ $slice['type'] }}', $event)"
                                    @mouseleave="hide"
                                />
                            @empty
                                <circle cx="80" cy="80" r="68" style="stroke: var(--chart-muted);" />
                            @endforelse
                        </svg>

                        @foreach ($damSlices as $slice)
                            <template v-if="position && active === '{{ $slice['type'] }}'">
                                <div
                                    class="absolute z-10 px-3 py-2 rounded-md border border-zinc-200 dark:border-cherry-700 bg-white dark:bg-cherry-800 shadow-lg whitespace-nowrap pointer-events-none"
                                    role="tooltip"
                                    data-asset-type-tooltip="{{ $slice['type'] }}"
                                    :style="position"
                                >
                                    <span class="flex items-center gap-2 text-sm font-semibold text-zinc-800 dark:text-slate-50">
                                        <span class="w-2 h-2 rounded-full shrink-0" style="background-color: {{ $damTypeMeta[$slice['type']]['color'] }}"></span>
                                        {{ $damTypeMeta[$slice['type']]['label'] }}
                                    </span>
                                    <span class="text-xs text-zinc-500 dark:text-slate-300">
                                        {{ number_format($slice['count']) }} · {{ $damDashboardStats::humanBytes($slice['size']) }} · {{ $slice['percent'] }}%
                                    </span>
                                </div>
                            </template>
                        @endforeach

                        <div class="flex flex-col flex-1 items-center justify-center">
                            <span class="text-xl font-semibold text-zinc-800 dark:text-slate-50 leading-none">
                                {{ number_format($damTotal) }}
                            </span>
                            <span class="text-xs text-zinc-400 dark:text-slate-500 mt-1">
                                @lang('dam::app.dashboard.total-assets')
                            </span>
                        </div>
                    </div>

                    <div class="flex flex-col gap-3 flex-1 min-w-0">
                        @foreach ($damTypes as $type)
                            @php $meta = $damTypeMeta[$type['type']]; @endphp
                            <div
                                class="flex items-center gap-2 text-sm transition-opacity"
                                @if ($type['count'] > 0)
                                    :class="{ 'opacity-40': active && active !== '{{ $type['type'] }}' }"
                                    @mouseenter="show('{{ $type['type'] }}')"
                                    @mouseleave="hide"
                                @endif
                            >
                                <span class="w-2 h-2 rounded-full shrink-0" style="background-color: {{ $meta['color'] }}"></span>
                                <span class="flex-1 truncate text-zinc-600 dark:text-slate-300">{{ $meta['label'] }}</span>
                                <span class="font-semibold text-zinc-800 dark:text-slate-50 shrink-0">
                                    {{ number_format($type['count']) }}
                                    <span class="font-normal text-zinc-400 dark:text-slate-500">
                                        · {{ \Webkul\DAM\Helpers\DashboardStats::humanBytes($type['size']) }}
                                        · {{ $damTotal > 0 ? round($type['count'] / $damTotal * 100) : 0 }}%
                                    </span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </v-dam-asset-types>
        </div>

        <div class="flex flex-col flex-1 min-w-[300px] p-4 bg-white dark:bg-cherry-900 rounded-lg box-shadow">
            <p class="text-sm font-semibold text-zinc-800 dark:text-slate-50 mb-4">
                @lang('dam::app.dashboard.health.title')
            </p>

            @if ($damTotal === 0)
                <p class="text-sm text-zinc-400 dark:text-slate-500 py-6 text-center">
                    @lang('dam::app.dashboard.health.empty')
                </p>
            @else
                @if ($damPimEnabled)
                    <div>
                        <div class="flex items-center justify-between gap-3 mb-2">
                            <span class="text-sm text-zinc-600 dark:text-slate-300">
                                @lang('dam::app.dashboard.health.catalog-usage')
                            </span>
                            <span class="text-2xl font-bold leading-none text-zinc-800 dark:text-slate-50">
                                {{ $damUsedPercent }}%
                            </span>
                        </div>

                        <div class="w-full h-2 rounded-full bg-zinc-100 dark:bg-cherry-800 overflow-hidden">
                            <svg class="block w-full h-full text-success" viewBox="0 0 100 2" preserveAspectRatio="none" aria-hidden="true">
                                @if ($damUsedPercent > 0)
                                    <line x1="0" y1="1" x2="{{ $damUsedPercent }}" y2="1" stroke="currentColor" stroke-width="8" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                                @endif
                            </svg>
                        </div>

                        <p class="text-xs text-zinc-500 dark:text-slate-400 mt-2">
                            @lang('dam::app.dashboard.health.catalog-usage-detail', [
                                'used'  => number_format($damHealth['linked']),
                                'total' => number_format($damTotal),
                            ])
                        </p>
                    </div>
                @endif

                <div @class(['flex gap-3 flex-wrap', 'mt-4' => $damPimEnabled]) @style(['margin-block: auto' => ! $damPimEnabled])>
                    @foreach ($damHealthTiles as $tile)
                        <div class="flex flex-col flex-1 min-w-0 p-3 rounded-md border border-zinc-100 dark:border-cherry-800">
                            <span class="text-2xl font-bold leading-none text-zinc-800 dark:text-slate-50">
                                {{ number_format($tile['count']) }}
                            </span>
                            <span class="text-sm text-zinc-600 dark:text-slate-300 mt-2">
                                {{ $tile['label'] }}
                            </span>
                            <span class="flex items-start gap-1.5 text-xs text-zinc-500 dark:text-slate-400 mt-1">
                                <span class="w-1.5 h-1.5 mt-1.5 rounded-full shrink-0" style="background-color: {{ $tile['color'] }};"></span>
                                {{ $tile['status'] }}
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @pushOnce('scripts')
        <script type="text/x-template" id="v-dam-asset-types-template">
            <slot :active="active" :position="position" :show="show" :hide="hide"></slot>
        </script>

        <script type="module">
            app.component('v-dam-asset-types', {
                template: '#v-dam-asset-types-template',

                data() {
                    return {
                        active: null,
                        position: null,
                    };
                },

                methods: {
                    show(type, event = null) {
                        this.active = type;
                        this.position = null;

                        if (event) {
                            const box = event.currentTarget.ownerSVGElement.getBoundingClientRect();

                            this.position = {
                                left: `${event.clientX - box.left + 14}px`,
                                top: `${event.clientY - box.top + 14}px`,
                            };
                        }
                    },

                    hide() {
                        this.active = null;
                        this.position = null;
                    },
                },
            });
        </script>
    @endPushOnce
@endif
