@inject('damDashboardStats', 'Webkul\DAM\Helpers\DashboardStats')

@if (bouncer()->hasPermission('dam'))
    @php
        $damStats = $damDashboardStats->all();
        $damTotals = $damStats['totals'];

        $damCards = [
            [
                'label' => trans('dam::app.dashboard.total-assets'),
                'value' => number_format($damTotals['assets']),
                'key'   => 'assets',
                'url'   => route('admin.dam.index'),
            ],
            [
                'label' => trans('dam::app.dashboard.added-recently'),
                'value' => number_format($damTotals['added_30d']),
                'key'   => 'added',
                'url'   => route('admin.dam.index'),
            ],
            [
                'label' => trans('dam::app.dashboard.untagged-assets'),
                'value' => number_format($damStats['health']['untagged']),
                'key'   => 'untagged',
                'url'   => route('admin.dam.index'),
            ],
            [
                'label' => trans('dam::app.dashboard.storage-used'),
                'value' => \Webkul\DAM\Helpers\DashboardStats::humanBytes($damTotals['storage']),
                'key'   => 'storage',
                'url'   => route('admin.dam.index'),
            ],
        ];

        $damGlyphs = [
            'assets' => '<svg x="15" y="14" width="36" height="36" viewBox="40 40 186 186" fill="none" stroke="currentColor" class="text-primary-600"><g class="text-primary-100" fill="currentColor" stroke="none" opacity="0.7"><rect x="67.6" y="46.3" width="138.8" height="163.4" rx="34"/><rect x="48" y="127" width="44" height="32" rx="7" transform="rotate(-15 64 143)"/><rect x="177.7" y="183.7" width="35.6" height="35.6" rx="7"/></g><path d="M67.584 111.666C67.584 80.8698 67.584 65.4675 77.7515 55.9043C87.919 46.3412 104.277 46.333 137.001 46.333H143.313C169.937 46.333 183.265 46.333 192.509 52.85M206.417 105.729V126.513C206.417 150.711 206.417 162.814 202.587 172.475M166.899 206.065C156.633 209.666 143.787 209.666 118.062 209.666C103.378 209.666 96.0285 209.666 90.1648 207.608C80.7323 204.293 73.2925 197.294 69.7727 188.417C67.584 182.896 67.584 180 67.584 172.475" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M177.688 201.5C177.688 193.104 177.688 188.904 180.296 186.296C182.904 183.688 187.102 183.688 195.5 183.688C203.896 183.688 208.096 183.688 210.704 186.296C213.312 188.904 213.312 193.102 213.312 201.5C213.312 209.896 213.312 214.096 210.704 216.704C208.096 219.312 203.898 219.312 195.5 219.312C187.104 219.312 182.904 219.312 180.296 216.704C177.688 214.096 177.688 209.898 177.688 201.5Z" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M201.5 200C203.433 200 205 198.433 205 196.5C205 194.567 203.433 193 201.5 193C199.567 193 198 194.567 198 196.5C198 198.433 199.567 200 201.5 200Z" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M203 218C201.381 206.817 184.102 204.456 179 205.096" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M206.417 128C206.417 135.219 203.549 142.142 198.444 147.247C193.34 152.352 186.416 155.22 179.197 155.22C173.758 155.22 167.347 154.272 162.064 155.685C159.756 156.306 157.651 157.522 155.962 159.212C154.272 160.901 153.056 163.006 152.435 165.313C151.022 170.597 151.97 177.008 151.97 182.447C151.97 186.022 151.265 189.561 149.898 192.864C148.53 196.166 146.525 199.167 143.997 201.694C141.47 204.222 138.469 206.227 135.166 207.595C131.864 208.963 128.325 209.667 124.75 209.667" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M114 87H160M114 107.416H133.714M114 128H160" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M207.487 82.3705C207.181 83.5198 206.655 84.5985 205.941 85.5453C205.226 86.492 204.337 87.2881 203.323 87.8882C202.31 88.4883 201.192 88.8807 200.033 89.0428C198.874 89.2049 197.698 89.1337 196.571 88.8331C191.84 87.5656 189.052 82.6153 190.348 77.778C190.654 76.6284 191.179 75.5491 191.894 74.6019C192.608 73.6547 193.498 72.8582 194.511 72.2577C195.525 71.6572 196.644 71.2646 197.802 71.1024C198.961 70.9401 200.138 71.0113 201.266 71.3119C205.996 72.5794 208.785 77.5297 207.487 82.3705ZM207.487 82.3705L213.591 59.5925C214.264 61.646 213.207 69.252 221.058 72.858" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><path d="M78.9773 132.848L79.1916 132.588C82.782 128.18 84.5772 125.977 86.574 126.276C88.5709 126.575 89.2586 129.142 90.6375 134.288L91.4087 137.166C92.7876 142.312 93.4764 144.883 91.8956 146.136C90.3159 147.394 87.6594 146.383 82.3474 144.365L82.0304 144.243M67.6191 157.782L69.723 157.219C76.6657 155.358 80.137 154.428 81.7863 151.966C83.4386 149.498 82.6257 146.464 80.9977 140.388L80.0111 136.707C78.3831 130.631 77.5691 127.593 74.9043 126.282C72.2449 124.974 68.7735 125.904 61.8308 127.765L59.727 128.328C52.7842 130.189 49.3129 131.119 47.6636 133.581C46.0113 136.049 46.8242 139.082 48.4534 145.163L49.4399 148.844C51.0668 154.916 51.8808 157.954 54.5456 159.265C57.205 160.573 60.6764 159.643 67.6191 157.782Z" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'storage' => '<g class="text-primary-100"><path d="M21 23C21 20.8 25.9 19 32 19C38.1 19 43 20.8 43 23V41C43 43.2 38.1 45 32 45C25.9 45 21 43.2 21 41V23Z" fill="currentColor" fill-opacity="0.7"/></g><g class="text-primary-600" stroke="currentColor" fill="none"><path d="M21 23C21 20.8 25.9 19 32 19C38.1 19 43 20.8 43 23V41C43 43.2 38.1 45 32 45C25.9 45 21 43.2 21 41V23Z" stroke-width="1.5"/><path d="M21 23C21 25.2 25.9 27 32 27C38.1 27 43 25.2 43 23" stroke-width="1.5"/><path d="M21 32C21 34.2 25.9 36 32 36C38.1 36 43 34.2 43 32" stroke-width="1.5"/></g>',
            'added' => '<g class="text-primary-100"><rect x="19" y="19" width="28" height="28" rx="4" fill="currentColor" fill-opacity="0.7"/></g><g class="text-primary-600" stroke="currentColor" fill="none"><rect x="19" y="19" width="28" height="28" rx="4" stroke-width="1.5"/><path d="M33 39V27M27.5 32.5L33 27L38.5 32.5" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></g>',
            'untagged' => '<g class="text-primary-100"><path d="M44 20H32.5C31.7 20 30.9 20.3 30.4 20.9L19.9 31.4C18.7 32.6 18.7 34.5 19.9 35.6L30.4 46.1C31.6 47.3 33.5 47.3 34.6 46.1L45.1 35.6C45.7 35.1 46 34.3 46 33.5V22C46 20.9 45.1 20 44 20Z" fill="currentColor" fill-opacity="0.7"/></g><g class="text-primary-600" stroke="currentColor" fill="none"><path d="M44 20H32.5C31.7 20 30.9 20.3 30.4 20.9L19.9 31.4C18.7 32.6 18.7 34.5 19.9 35.6L30.4 46.1C31.6 47.3 33.5 47.3 34.6 46.1L45.1 35.6C45.7 35.1 46 34.3 46 33.5V22C46 20.9 45.1 20 44 20Z" stroke-width="1.5" stroke-linejoin="round"/><circle cx="40" cy="26" r="2.3" stroke-width="1.5"/></g>',
        ];
    @endphp

    <div class="flex items-center justify-between gap-3 mt-4 mb-4">
        <p class="text-base text-zinc-800 dark:text-slate-50 font-bold">
            @lang('dam::app.dashboard.overview')
        </p>
    </div>

    <div class="flex gap-4 flex-wrap mb-4">
        @foreach ($damCards as $card)
            <a
                href="{{ $card['url'] }}"
                class="flex gap-3 p-4 bg-white dark:bg-cherry-900 box-shadow rounded-lg flex-1 min-w-[200px] no-underline transition-all hover:shadow-md hover:-translate-y-0.5"
            >
                <svg class="shrink-0" width="60" height="60" viewBox="0 0 66 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M0.306641 12.8C0.306641 5.73076 6.0374 0 13.1066 0H52.5833C59.6525 0 65.3833 5.73076 65.3833 12.8V51.2C65.3833 58.2692 59.6525 64 52.5833 64H13.1066C6.03739 64 0.306641 58.2692 0.306641 51.2V12.8Z" style="fill: rgb(var(--c-primary-500) / 0.2);"/>
                    {!! $damGlyphs[$card['key']] !!}
                </svg>

                <div class="grid gap-2.5 place-content-start">
                    <p class="text-sm text-zinc-600 dark:text-slate-300">
                        {{ $card['label'] }}
                    </p>
                    <p class="text-3xl text-zinc-800 leading-none dark:text-slate-50 font-semibold">
                        {{ $card['value'] }}
                    </p>
                </div>
            </a>
        @endforeach
    </div>
@endif
