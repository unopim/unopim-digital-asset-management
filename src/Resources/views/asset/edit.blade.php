<x-dam::layouts.with-history.asset :return-directory-id="$directory?->id" >
    <x-slot:title>
        @lang('dam::app.admin.dam.asset.edit.title')
    </x-slot:title>

    @include('dam::components.download-script')

    <x-slot:entityName>
        asset
    </x-slot>

    <x-slot:label>
        {{ ucfirst($asset->file_name) }}
    </x-slot>

    <x-slot:fileIcon>
        <v-dam-file-type-icon initial-type="{{ $asset->file_type }}"></v-dam-file-type-icon>
    </x-slot:fileIcon>

    <x-slot:button-one>
        <v-custom-download>
        </v-custom-download>
    </x-slot>

    <x-slot:button-two>
        <v-rename-asset>
        </v-rename-asset>
    </x-slot>

    <x-slot:button-three>
        <v-reupload-asset>
        </v-reupload-asset>
    </x-slot>

    <x-slot:button-four>
        <v-delete-asset>
        </v-delete-asset>
    </x-slot>

    @php
        $items = [
            [
                'url' => '?',
                'code' => 'preview',
                'name' => 'dam::app.admin.dam.asset.edit.tab.preview',
                'icon' => 'icon-dam-preview',
            ],
        ];

        if (bouncer()->hasPermission('dam.asset.meta_data')) {
            $items[] = [
                'url'  => '?meta-data',
                'code' => 'meta-data',
                'name' => 'dam::app.admin.dam.asset.edit.embedded_meta_info',
                'icon' => 'icon-manage-column',
            ];
        }

        if (bouncer()->hasPermission('dam.asset.property')) {
            $items[] = [
                'url'   => '?properties',
                'code'  => 'properties',
                'name'  => 'dam::app.admin.dam.asset.edit.tab.properties',
                'icon'  => 'icon-dam-properties',
                'badge' => $asset->properties()->count(),
            ];
        }

        if (bouncer()->hasPermission('dam.asset.comment')) {
            $items[] = [
                'url'   => '?comments',
                'code'  => 'comments',
                'name'  => 'dam::app.admin.dam.asset.edit.tab.comments',
                'icon'  => 'icon-dam-notes',
                'badge' => \Webkul\DAM\Models\AssetComments::where('dam_asset_id', $asset->id)->count(),
            ];
        }

        if (dam_pim_enabled() && bouncer()->hasPermission('dam.asset.linked_resources')) {
            $items[] = [
                'url'   => '?linked-resources',
                'code'  => 'linked-resources',
                'name'  => 'dam::app.admin.dam.asset.edit.tab.linked_resources',
                'icon'  => 'icon-dam-link',
                'badge' => $asset->resources()->count(),
            ];
        }

        if (bouncer()->hasPermission('history.view')) {
            $items[] = [
                'url' => '?history',
                'code' => 'history',
                'name' => 'dam::app.admin.dam.asset.edit.tab.history',
                'icon' => 'icon-information',
            ];
        }

    @endphp

    <x-slot:counter>
        <v-dam-asset-counter
            :initial-position="{{ $assetPosition }}"
            :initial-total="{{ $assetTotal }}"
        ></v-dam-asset-counter>
    </x-slot:counter>

    <x-slot:add-tabs :items="$items"></x-slot:add-tabs>

    {!! view_render_event('unopim.dam.admin.asset.edit.before') !!}
    
    <v-edit-asset></v-edit-asset>

    <x-slot:properties>
        {!! view_render_event('unopim.admin.dam.assets.edit.properties.before') !!}
        @include('dam::asset.properties.index')
        {!! view_render_event('unopim.admin.dam.assets.edit.properties.after') !!}
    </x-slot:properties>

    <x-slot:comments>
        {!! view_render_event('unopim.admin.dam.assets.edit.properties.before') !!}
        @include('dam::asset..comments.index')
        {!! view_render_event('unopim.admin.dam.assets.edit.properties.after') !!}
    </x-slot:comments>

    <x-slot:linked_resources>
        @if (dam_pim_enabled() && bouncer()->hasPermission('dam.asset.linked_resources.index'))
            @include('dam::asset.linked-resources.index', ['assetId' => $asset->id])
        @endif
    </x-slot:linked_resources>

    <x-slot:meta_data>
        @include('dam::asset.meta-data.index', ['asset' => $asset])
    </x-slot:meta_data>

    <x-slot:navButtons>
        <v-share-asset-button :asset-id="{{ $asset->id }}"></v-share-asset-button>

        <v-share-link-modal></v-share-link-modal>
    </x-slot:navButtons>

    @if (dam_pim_enabled())
        {!! view_render_event('unopim.dam.admin.asset.edit.after') !!}
    @endif

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-edit-asset-template"
        >
            @if (dam_pim_enabled())
                {!! view_render_event('unopim.dam.asset.edit.before') !!}
            @endif

            <x-admin::form
                :action="route('admin.dam.assets.update', $asset->id)"
                enctype="multipart/form-data"
                method="PUT"
                ajax
            >
                <div class="flex gap-2.5 mt-3.5 flex-wrap">
                    <div class="flex gap-2.5 mt-3.5 w-full flex-wrap">

                        <div class="flex flex-col flex-1 bg-white dark:bg-cherry-900 rounded-lg box-shadow min-h-0">

                            <div class="relative flex flex-1 min-h-0">
                                <div class="group relative flex flex-col flex-1 gap-2 overflow-y-auto overflow-x-hidden items-center justify-start py-2 min-w-0">
                                    <button
                                        v-if="prevAssetId"
                                        type="button"
                                        class="absolute left-2 top-1/2 -translate-y-1/2 z-10 opacity-0 group-hover:opacity-100 focus-visible:opacity-100 flex w-9 h-9 items-center justify-center rounded-full bg-white dark:bg-gray-600 border-2 border-gray-300 dark:border-gray-500 shadow text-gray-700 dark:text-gray-100 hover:bg-primary-50 hover:text-primary-700 hover:border-primary-500 dark:hover:bg-primary-800 dark:hover:text-primary-200 dark:hover:border-primary-500 transition"
                                        :class="{ 'pointer-events-none': isNavigating }"
                                        title="{{ trans('dam::app.admin.dam.asset.edit.previous') }}"
                                        aria-label="{{ trans('dam::app.admin.dam.asset.edit.previous') }}"
                                        @click.stop="navigateTo(prevAssetId)"
                                    >
                                        <span class="text-2xl leading-none" aria-hidden="true">&#8249;</span>
                                    </button>

                                    <button
                                        v-if="nextAssetId"
                                        type="button"
                                        class="absolute right-2 top-1/2 -translate-y-1/2 z-10 opacity-0 group-hover:opacity-100 focus-visible:opacity-100 flex w-9 h-9 items-center justify-center rounded-full bg-white dark:bg-gray-600 border-2 border-gray-300 dark:border-gray-500 shadow text-gray-700 dark:text-gray-100 hover:bg-primary-50 hover:text-primary-700 hover:border-primary-500 dark:hover:bg-primary-800 dark:hover:text-primary-200 dark:hover:border-primary-500 transition"
                                        :class="{ 'pointer-events-none': isNavigating }"
                                        title="{{ trans('dam::app.admin.dam.asset.edit.next') }}"
                                        aria-label="{{ trans('dam::app.admin.dam.asset.edit.next') }}"
                                        @click.stop="navigateTo(nextAssetId)"
                                    >
                                        <span class="text-2xl leading-none" aria-hidden="true">&#8250;</span>
                                    </button>

                                    @if (dam_pim_enabled())
                                        {!! view_render_event('unopim.dam.asset.edit.card.general.before', ['asset' => $asset]) !!}
                                    @endif

                                    <v-asset-preview-modal></v-asset-preview-modal>

                                    @if (dam_pim_enabled())
                                        {!! view_render_event('unopim.dam.asset.edit.card.general.after', ['asset' => $asset]) !!}
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-col gap-5 w-[360px] max-w-full h-full max-sm:w-full bg-white dark:bg-cherry-900 rounded-lg box-shadow p-4">
                            {!! view_render_event('unopim.dam.asset.edit.card.accordian.tags.before', ['asset' => $asset]) !!}

                            <x-admin::accordion>
                                <x-slot:header>
                                    <p class="p-2.5 text-gray-800 dark:text-white text-base font-semibold">
                                        @lang('dam::app.admin.dam.asset.edit.tags')
                                    </p>
                                </x-slot>

                                <x-slot:content class="gap-4">
                                    <div :key="tagComponentKey">
                                        <x-admin::form.control-group>
                                            <x-admin::form.control-group.control
                                                type="tagging"
                                                id="tags"
                                                name="tags"
                                                ::options="tagOptions"
                                                v-model="tagValues"
                                                :label="trans('dam::app.admin.dam.asset.edit.tags')"
                                                :placeholder="trans('dam::app.admin.dam.asset.edit.select-tags')"
                                                track-by="id"
                                                label-by="name"
                                                @add-option="onTaggingChange($event)"
                                                @select-option="onTaggingChange($event)"
                                                @remove-option="onTaggingRemove($event)"
                                            />

                                            <x-admin::form.control-group.error control-name="tags" />

                                        </x-admin::form.control-group>
                                    </div>

                                    @if ($canAiTag)
                                        <button
                                            v-if="asset.file_type === 'image' && ! aiTagsGenerated"
                                            type="button"
                                            class="secondary-button w-full justify-center"
                                            :disabled="aiTaggingPending || aiTagRequesting"
                                            @click="generateAiTags"
                                        >
                                            <span v-if="aiTaggingPending || aiTagRequesting">@lang('dam::app.admin.dam.tag.mass-action.ai-tag-in-progress')</span>
                                            <span v-else>@lang('dam::app.admin.dam.tag.mass-action.ai-tag')</span>
                                        </button>
                                    @endif
                                </x-slot>
                            </x-admin::accordion>

                            {!! view_render_event('unopim.dam.asset.edit.card.accordian.tags.after', ['asset' => $asset]) !!}

                            @if (dam_pim_enabled())
                                {!! view_render_event('unopim.dam.asset.edit.card.accordian.details.before', ['asset' => $asset]) !!}
                            @endif

                            <x-admin::accordion>
                                <x-slot:header>
                                    <p class="p-2.5 text-gray-800 dark:text-white text-base font-semibold">
                                        @lang('dam::app.admin.dam.asset.edit.details')
                                    </p>
                                </x-slot>

                                <x-slot:content class="gap-4">
                                    <template v-if="displayFileSize">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.size')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right">@{{ displayFileSize }}</span>
                                        </div>
                                    </template>
                                    <template v-if="asset.file_type === 'image' && displayWidth && displayHeight">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.dimensions')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right">@{{ displayWidth }} × @{{ displayHeight }} px</span>
                                        </div>
                                    </template>
                                    <template v-if="displayExtension">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.type')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right">@{{ displayExtension.toUpperCase() }}</span>
                                        </div>
                                    </template>
                                    <template v-if="displayMimeType">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.preview-modal.mime')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right break-all">@{{ displayMimeType }}</span>
                                        </div>
                                    </template>
                                    <template v-if="displayCreatedAt">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.created-at')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right">@{{ displayCreatedAt }}</span>
                                        </div>
                                    </template>
                                    <template v-if="displayUpdatedAt">
                                        <div class="flex justify-between py-2 gap-4 border-b border-gray-50 dark:border-gray-700 last:border-0">
                                            <span class="text-xs text-gray-400 dark:text-gray-500 shrink-0">@lang('dam::app.admin.dam.asset.edit.updated-at')</span>
                                            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 text-right">@{{ displayUpdatedAt }}</span>
                                        </div>
                                    </template>
                                </x-slot>
                            </x-admin::accordion>

                            @if (dam_pim_enabled())
                                {!! view_render_event('unopim.dam.asset.edit.card.accordian.details.after', ['asset' => $asset]) !!}
                            @endif

                            {!! view_render_event('unopim.dam.asset.edit.card.accordian.directory_path.before', ['asset' => $asset]) !!}

                            <x-admin::accordion>
                                <x-slot:header>
                                    <p class="p-2.5 text-gray-800 dark:text-white text-base font-semibold">
                                        @lang('dam::app.admin.dam.asset.edit.directory-path')
                                    </p>
                                </x-slot>
                                <x-slot:content>
                                    <p class="text-sm text-zinc-600 !leading-normal dark:text-slate-300 break-all">@{{ displayAssetPath }}</p>
                                </x-slot>
                            </x-admin::accordion>

                            {!! view_render_event('unopim.dam.asset.edit.card.accordian.directory_path.after', ['asset' => $asset]) !!}
                        </div>
                    </div>
                </div>
            </x-admin::form>

            @if (dam_pim_enabled())
                {!! view_render_event('unopim.dam.asset.edit.after') !!}
            @endif

        </script>

        <script type="module">
            app.component('v-edit-asset', {
                template: '#v-edit-asset-template',

                data: function() {
                    return {
                        asset:        @json($asset),
                        prevAssetId:  @json($asset->previousAssetId),
                        nextAssetId:  @json($asset->nextAssetId),
                        isNavigating: false,
                        displayFileName:  @js($asset->file_name),
                        displayFileSize:  @js($fileSize ?? null),
                        displayWidth:     @js($asset->width ?? ''),
                        displayHeight:    @js($asset->height ?? ''),
                        displayExtension: @js($asset->extension ?? ''),
                        displayMimeType:  @js($asset->mime_type ?? ''),
                        displayCreatedAt: @js($asset->created_at?->format('d M Y, H:i')),
                        displayUpdatedAt: @js($asset->updated_at?->format('d M Y, H:i')),
                        displayAssetPath: @js($asset->getPathWithOutFileSystemRoot() ?? ''),
                        displayTags:      @json($asset->tags ?? []),
                        tagValues:        @js(json_encode($asset->tags->pluck('id')->values()->all())),
                        tagComponentKey:  0,
                        tagOptions:       @json($tags),
                        aiTaggingPending: @json($aiTaggingPending),
                        aiTaggingTimer:   null,
                        aiTagRequesting:  false,
                        aiTagsGenerated:  false,
                        aiTagsChanged:    false,
                    };
                },

                mounted() {
                    this.scheduleAiTagRefresh();
                },

                beforeUnmount() {
                    clearTimeout(this.aiTaggingTimer);
                },

                methods: {
                    scheduleAiTagRefresh() {
                        clearTimeout(this.aiTaggingTimer);

                        if (! this.aiTaggingPending) {
                            return;
                        }

                        this.aiTaggingTimer = setTimeout(() => this.refreshAiTags(), 5000);
                    },

                    async refreshAiTags() {
                        const assetId = this.asset.id;

                        try {
                            const { data } = await this.$axios.get(
                                `{{ route('admin.dam.assets.show', ':id') }}`.replace(':id', assetId)
                            );

                            if (assetId !== this.asset.id || ! data.success) {
                                return;
                            }

                            if (this.applyTags(data.tags ?? [])) {
                                this.aiTagsChanged = true;
                            }

                            this.aiTaggingPending = !! data.aiTaggingPending;

                            if (! this.aiTaggingPending) {
                                this.aiTagsGenerated = this.aiTagsChanged;

                                this.$emitter.emit('add-flash', this.aiTagsChanged
                                    ? { type: 'success', message: @json(trans('dam::app.admin.dam.tag.mass-action.ai-tag-success')) }
                                    : { type: 'warning', message: @json(trans('dam::app.admin.dam.tag.mass-action.ai-tag-no-new-tags')) });

                                this.aiTagsChanged = false;
                            }
                        } catch (e) {
                            this.aiTaggingPending = false;
                        }

                        this.scheduleAiTagRefresh();
                    },

                    generateAiTags() {
                        this.aiTagRequesting = true;

                        this.$axios.post("{{ route('admin.dam.assets.mass_ai_tag') }}", { indices: [this.asset.id] })
                            .then((response) => {
                                this.$emitter.emit('add-flash', { type: 'success', message: response.data.message });
                                this.aiTaggingPending = true;
                                this.aiTagsChanged    = false;
                                this.scheduleAiTagRefresh();
                            })
                            .catch((error) => {
                                this.$emitter.emit('add-flash', { type: 'error', message: error.response?.data?.message });
                            })
                            .finally(() => {
                                this.aiTagRequesting = false;
                            });
                    },

                    mergeTagOptions(tags) {
                        tags.forEach((tag) => {
                            if (! this.tagOptions.some(option => option.id === tag.id)) {
                                this.tagOptions.push(tag);
                            }
                        });
                    },

                    applyTags(tags) {
                        const ids = tags.map(t => t.id);
                        const currentIds = this.displayTags.map(t => t.id);

                        this.mergeTagOptions(tags);

                        if (ids.length === currentIds.length && ids.every(id => currentIds.includes(id))) {
                            return false;
                        }

                        this.displayTags     = tags;
                        this.tagValues       = JSON.stringify(ids);
                        this.tagComponentKey += 1;

                        return true;
                    },

                    async navigateTo(id) {
                        if (!id || this.isNavigating) return;
                        this.isNavigating = true;
                        try {
                            const { data } = await this.$axios.get(
                                `{{ route('admin.dam.assets.show', ':id') }}`.replace(':id', id)
                            );
                            if (!data.success) return;
                            history.pushState({ assetId: id }, '', data.editUrl);
                            this.$emitter.emit('dam-asset-changed', data);
                            this.asset            = data.asset;
                            this.prevAssetId      = data.previousAssetId;
                            this.nextAssetId      = data.nextAssetId;
                            this.displayFileName  = data.asset.file_name;
                            this.displayFileSize  = data.fileSize ?? null;
                            this.displayWidth     = data.width ?? '';
                            this.displayHeight    = data.height ?? '';
                            this.displayExtension = data.asset.extension ?? '';
                            this.displayMimeType  = data.asset.mime_type ?? '';
                            this.displayCreatedAt = data.createdAtFormatted ?? '';
                            this.displayUpdatedAt = data.updatedAtFormatted ?? '';
                            this.displayAssetPath = data.assetPath ?? '';
                            this.mergeTagOptions(data.tags ?? []);
                            this.displayTags      = data.tags ?? [];
                            this.tagValues        = JSON.stringify((data.tags ?? []).map(t => t.id ?? t));
                            this.tagComponentKey  += 1;
                            this.aiTaggingPending = !! data.aiTaggingPending;
                            this.aiTagsGenerated  = false;
                            this.aiTagsChanged    = false;
                            this.scheduleAiTagRefresh();
                        } catch (e) {
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: @json(trans('dam::app.admin.dam.asset.datagrid.not-found-to-show')),
                            });
                        } finally {
                            this.isNavigating = false;
                        }
                    },

                    onTaggingChange(event) {
                        const changedValue = event.target.value;
                        if (changedValue) {
                            const formData = new FormData();
                            const tagValue = typeof changedValue === 'object' ? changedValue.name : changedValue;
                            formData.append('tag', tagValue);
                            if (this.asset) {
                                formData.append('asset_id', this.asset.id);
                            }

                            this.addOrUpdateTag(formData);
                        }
                    },
                    onTaggingRemove(event) {
                        const changedValue = event.target.value;
                        if (changedValue) {
                            const formData = new FormData();

                            const tagValue = typeof changedValue === 'object' ? changedValue.name : changedValue;
                            formData.append('tag', tagValue);

                            if (this.asset) {
                                formData.append('asset_id', this.asset.id);
                            }

                            this.removeTag(formData);
                        }
                    },
                    addOrUpdateTag(formData) {
                        this.$axios.post("{{ route('admin.dam.assets.tag') }}", formData).then((response) => {
                            this.$emitter.emit('uploaded-assets', response.data.file);
                        }).catch((error) => {
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: error.response.data.message
                            });
                            console.error('Upload failed:', error);
                        });
                    },
                    removeTag(formData) {
                        this.$axios.post("{{ route('admin.dam.assets.remove-tag') }}", formData).then((response) => {
                            this.$emitter.emit('uploaded-assets', response.data.file);

                        }).catch((error) => {
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: error.response.data.message
                            });
                            console.error('Upload failed:', error);
                        });
                    }
                }
            });
        </script>

        @include('dam::asset.preview-modal')

        <script type="module">
            app.component('v-dam-tab-badge', {
                props: {
                    tabCode:      { type: String, required: true },
                    initialCount: { type: Number, default: 0 },
                },
                template: `<span v-if="count > 0" :data-tab-badge="tabCode" class="text-xs font-semibold bg-primary-100 text-primary-700 dark:bg-primary-900 dark:text-primary-200 rounded-full px-1.5 min-w-[1.25rem] text-center leading-5">@{{ count }}</span>`,
                data() {
                    return { count: this.initialCount };
                },
                mounted() {
                    this._onAssetChange = (data) => {
                        if (data.badgeCounts && this.tabCode in data.badgeCounts) {
                            this.count = data.badgeCounts[this.tabCode];
                        }
                    };
                    this._onBadgeDelta = (data) => {
                        if (data.tab === this.tabCode) {
                            this.count = Math.max(0, this.count + data.delta);
                        }
                    };
                    this.$emitter.on('dam-asset-changed', this._onAssetChange);
                    this.$emitter.on('dam-badge-delta', this._onBadgeDelta);
                },
                beforeUnmount() {
                    if (this._onAssetChange) this.$emitter.off('dam-asset-changed', this._onAssetChange);
                    if (this._onBadgeDelta)  this.$emitter.off('dam-badge-delta', this._onBadgeDelta);
                },
            });
        </script>

        <script type="module">
            (() => {
                const assetId = {{ $asset->id }};
                const editPath = `/edit/${assetId}/`;

                if (window.__damBadgeInterceptorId !== undefined) {
                    window.axios.interceptors.response.eject(window.__damBadgeInterceptorId);
                }

                window.__damBadgeInterceptorId = window.axios.interceptors.response.use(function(response) {
                    const method = (response.config.method || '').toLowerCase();
                    const url    = response.config.url || '';

                    if (!['post', 'delete'].includes(method) || !url.includes(editPath)) {
                        return response;
                    }

                    const emitter = app.config.globalProperties.$emitter;

                    if (url.includes('/comment/create') && method === 'post') {
                        emitter.emit('dam-badge-delta', { tab: 'comments', delta: +1 });
                    } else if (url.includes('/comment/delete') && method === 'delete') {
                        emitter.emit('dam-badge-delta', { tab: 'comments', delta: -1 });
                    } else if (url.includes('/properties/create') && method === 'post') {
                        emitter.emit('dam-badge-delta', { tab: 'properties', delta: +1 });
                    } else if (url.includes('/properties/destroy/') && method === 'delete') {
                        emitter.emit('dam-badge-delta', { tab: 'properties', delta: -1 });
                    } else if (url.includes('/properties/mass-delete') && method === 'post') {
                        let count = 1;
                        try {
                            const body = response.config.data;
                            if (body instanceof FormData) {
                                const vals = [...body.getAll('indices[]'), ...body.getAll('indices')];
                                if (vals.length) count = vals.length;
                            }
                        } catch (_) {}
                        emitter.emit('dam-badge-delta', { tab: 'properties', delta: -count });
                    }

                    return response;
                });
            })();
        </script>

        <script type="module">
            app.component('v-dam-file-type-icon', {
                props: {
                    initialType: { type: String, default: '' },
                },
                template: `
                    <div class="w-8 h-8 rounded-lg bg-primary-100 dark:bg-primary-900 flex items-center justify-center shrink-0">
                        <span :class="['text-lg text-primary-600 dark:text-primary-300', iconClass]"></span>
                    </div>
                `,
                data() {
                    return { fileType: this.initialType };
                },
                computed: {
                    iconClass() {
                        const map = {
                            image:    'icon-dam-image',
                            video:    'icon-dam-video',
                            audio:    'icon-dam-audio',
                            document: 'icon-dam-doc',
                        };
                        return map[this.fileType] || 'icon-dam-doc';
                    },
                },
                mounted() {
                    this._onAssetChange = (data) => {
                        if (data.asset?.file_type) this.fileType = data.asset.file_type;
                    };
                    this.$emitter.on('dam-asset-changed', this._onAssetChange);
                },
                beforeUnmount() {
                    if (this._onAssetChange) {
                        this.$emitter.off('dam-asset-changed', this._onAssetChange);
                    }
                },
            });
        </script>

        <script type="module">
            app.component('v-dam-asset-counter', {
                props: {
                    initialPosition: { type: Number, required: true },
                    initialTotal:    { type: Number, required: true },
                },
                template: `<span class="text-sm text-gray-500 bg-gray-100 dark:bg-gray-700 dark:text-gray-400 border border-gray-200 dark:border-gray-600 rounded-full px-2 py-0.5 whitespace-nowrap">@{{ position }} of @{{ total }}</span>`,
                data() {
                    return {
                        position: this.initialPosition,
                        total:    this.initialTotal,
                    };
                },
                mounted() {
                    this._onAssetChange = (data) => {
                        this.position = data.assetPosition;
                        this.total    = data.assetTotal;
                    };
                    this.$emitter.on('dam-asset-changed', this._onAssetChange);
                },
                beforeUnmount() {
                    if (this._onAssetChange) {
                        this.$emitter.off('dam-asset-changed', this._onAssetChange);
                    }
                },
            });
        </script>

        <script
            type="text/x-template"
            id="v-custom-download-template"
        >

            @if (bouncer()->hasPermission('dam.asset.download'))

                @if($asset->extension ==='svg')
                <button class="primary-button"
                    :disabled="isLocked"
                    :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked }"
                    @click="svgDownloadModel">
                    <span class="text-xl text-gray-50 icon-dam-download"></span>
                    <span>@lang('dam::app.admin.dam.asset.edit.button.custom_download')</span>
                </button>
                @elseif ($asset->file_type === 'image')
                    <button class="primary-button"
                        :disabled="isLocked"
                        :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked }"
                        @click="customDownloadModel">
                        <span class="text-xl text-gray-50 icon-dam-download"></span>
                        <span>@lang('dam::app.admin.dam.asset.edit.button.custom_download')</span>
                    </button>
                @else
                    <button class="primary-button"
                        :disabled="isLocked"
                        :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked }"
                        @click="downloadItem">
                        <span class="text-xl text-gray-50 icon-dam-download"></span>
                        <span>@lang('dam::app.admin.dam.asset.edit.button.download')</span>
                    </button>
                @endif
            @endif

            <div style="position: absolute; width: 0; height: 0; overflow: visible;">
            <x-admin::form
                v-slot="{ meta, errors, handleSubmit }"
                as="div"
                ref="modalForm"
            >
                <form
                    @submit.prevent="handleSubmit($event, customDownload)"
                    ref="assetCustomDownloadForm"
                >
                    <x-admin::modal ref="assetCustomDownloadModal">
                        <x-slot:header>
                            <p
                                class="text-lg text-gray-800 dark:text-white font-bold"
                            >
                                @lang('dam::app.admin.dam.asset.edit.custom-download.title')
                            </p>
                        </x-slot>

                        <x-slot:content>
                            {!! view_render_event('unopim.admin.dam.asset.custom_download.before') !!}

                            <x-admin::form.control-group.control
                                type="hidden"
                                name="id"
                                v-model="selectedItem"
                            />

                            <x-admin::form.control-group>
                                <x-admin::form.control-group.label class="required">
                                    @lang('dam::app.admin.dam.asset.edit.custom-download.format')
                                </x-admin::form.control-group.label>

                                <x-admin::form.control-group.control
                                    type="select"
                                    name="format"
                                    class="cursor-pointer"
                                    rules="required"
                                    :value="old('format')"
                                    :label="trans('dam::app.admin.dam.asset.edit.custom-download.format')"
                                    :placeholder="trans('dam::app.admin.dam.asset.edit.custom-download.format')"
                                    v-model="selectedItemExtension"
                                    ::options="supportedExtensionTypes"
                                    track-by="value"
                                    label-by="label"
                                />

                                <x-admin::form.control-group.error control-name="format" />
                            </x-admin::form.control-group>

                            <div class="flex gap-4 items-top">
                                <x-admin::form.control-group>
                                    <x-admin::form.control-group.label class="required">
                                        @lang('dam::app.admin.dam.asset.edit.custom-download.width')
                                    </x-admin::form.control-group.label>

                                    <x-admin::form.control-group.control
                                        type="text"
                                        name="width"
                                        rules="required|integer|min_value:1|max_value:{{ app(\Webkul\DAM\Services\ImageEditLimits::class)->maxDimension() }}"
                                        :value="old('width')"
                                        v-model="selectedItemWidth"
                                        :label="trans('dam::app.admin.dam.asset.edit.custom-download.width')"
                                        :placeholder="trans('dam::app.admin.dam.asset.edit.custom-download.width-placeholder')"
                                    />

                                    <x-admin::form.control-group.error control-name="width" />
                                </x-admin::form.control-group>

                                <x-admin::form.control-group>
                                    <x-admin::form.control-group.label class="required">
                                        @lang('dam::app.admin.dam.asset.edit.custom-download.height')
                                    </x-admin::form.control-group.label>

                                    <x-admin::form.control-group.control
                                        type="text"
                                        name="height"
                                        rules="required|integer|min_value:1|max_value:{{ app(\Webkul\DAM\Services\ImageEditLimits::class)->maxDimension() }}"
                                        :value="old('height')"
                                        v-model="selectedItemHeight"
                                        :label="trans('dam::app.admin.dam.asset.edit.custom-download.height')"
                                        :placeholder="trans('dam::app.admin.dam.asset.edit.custom-download.height-placeholder')"
                                    />

                                    <x-admin::form.control-group.error control-name="height" />
                                </x-admin::form.control-group>
                            </div>

                            {!! view_render_event('unopim.admin.dam.asset.custom_download.after') !!}
                        </x-slot>

                        <x-slot:footer>
                            <div class="flex gap-x-2.5 items-center">
                                <button
                                    type="submit"
                                    class="primary-button"
                                >
                                    @lang('dam::app.admin.dam.asset.edit.custom-download.download-btn')
                                </button>
                            </div>
                        </x-slot>
                    </x-admin::modal>
                </form>
            </x-admin::form>

            <x-admin::form
                v-slot="{ meta, errors, handleSubmit }"
                as="div"
                ref="modalForm"
            >
                <form
                    @submit.prevent="handleSubmit($event, svgCustomDownload)"
                    ref="svgCustomDownloadForm"
                >
                    <x-admin::modal ref="svgCustomDownloadModal">
                        <x-slot:header>
                            <p
                                class="text-lg text-gray-800 dark:text-white font-bold"
                            >
                                @lang('dam::app.admin.dam.asset.edit.custom-download.title')
                            </p>
                        </x-slot>

                        <x-slot:content>
                            {!! view_render_event('unopim.admin.dam.asset.custom_download.before') !!}

                            <x-admin::form.control-group.control
                                type="hidden"
                                name="id"
                                v-model="selectedItem"
                            />

                            <x-admin::form.control-group>
                                <x-admin::form.control-group.label class="required">
                                    @lang('dam::app.admin.dam.asset.edit.custom-download.format')
                                </x-admin::form.control-group.label>

                                <x-admin::form.control-group.control
                                    type="select"
                                    name="format"
                                    class="cursor-pointer"
                                    rules="required"
                                    :value="old('format')"
                                    :label="trans('dam::app.admin.dam.asset.edit.custom-download.format')"
                                    :placeholder="trans('dam::app.admin.dam.asset.edit.custom-download.format')"
                                    v-model="selectedItemExtension"
                                    ::options="supportedExtensionTypes"
                                    track-by="value"
                                    label-by="label"
                                />

                                <x-admin::form.control-group.error control-name="format" />
                            </x-admin::form.control-group>

                            {!! view_render_event('unopim.admin.dam.asset.custom_download.after') !!}
                        </x-slot>

                        <x-slot:footer>
                            <div class="flex gap-x-2.5 items-center">
                                <button
                                    type="submit"
                                    class="primary-button"
                                >
                                    @lang('dam::app.admin.dam.asset.edit.custom-download.download-btn')
                                </button>
                            </div>
                        </x-slot>
                    </x-admin::modal>
                </form>
            </x-admin::form>
            </div>

        </script>

        <script type="module">
            app.component('v-custom-download', {
                template: '#v-custom-download-template',
                data() {
                    const selectedItem = @json($asset);
                    return {
                        selectedItem: selectedItem,
                        isLocked: false,
                        onLockChange: null,
                        supportedExtensionTypes: [{
                                label: "@lang('dam::app.admin.dam.asset.edit.custom-download.extension-types.original')",
                                value: selectedItem?.extension,
                            },
                            {
                                label: "@lang('dam::app.admin.dam.asset.edit.custom-download.extension-types.jpg')",
                                value: 'jpg'
                            },
                            {
                                label: "@lang('dam::app.admin.dam.asset.edit.custom-download.extension-types.jpeg')",
                                value: 'jpeg'
                            },
                            {
                                label: "@lang('dam::app.admin.dam.asset.edit.custom-download.extension-types.png')",
                                value: 'png'
                            },
                            {
                                label: "@lang('dam::app.admin.dam.asset.edit.custom-download.extension-types.webp')",
                                value: 'webp'
                            },
                        ],

                        selectedItemExtension: selectedItem?.extension,
                        selectedItemWidth: selectedItem?.width ?? 0,
                        selectedItemHeight: selectedItem?.height ?? 0,
                    };
                },
                mounted() {
                    this.onLockChange = (locked) => { this.isLocked = !!locked; };
                    this.$emitter.on('dam-asset-action-locked', this.onLockChange);
                },
                unmounted() {
                    if (this.onLockChange) {
                        this.$emitter.off('dam-asset-action-locked', this.onLockChange);
                    }
                },
                methods: {

                    svgDownloadModel() {
                        this.$refs.svgCustomDownloadModal.toggle();
                    },
                    svgCustomDownload(params, {
                        resetForm,
                        setErrors
                    }) {
                        const format = (() => {
                            try {
                                return JSON.parse(params.format).value;
                            } catch (e) {
                                return params.format;
                            }
                        })();

                        let downloadLink = `{{ route('admin.dam.assets.custom_download', ':id') }}`.replace(':id', this.selectedItem.id) + `?format=${format}`;

                        this.selectedItemExtension = this.selectedItem?.extension;

                        this.$refs.svgCustomDownloadModal.close();

                        window.damStartDownload(downloadLink);
                    },
                    customDownloadModel() {
                        this.$refs.assetCustomDownloadModal.toggle();
                    },
                    customDownload(params, {
                        resetForm,
                        setErrors
                    }) {
                        const format = (() => {
                            try {
                                return JSON.parse(params.format).value;
                            } catch (e) {
                                return params.format;
                            }
                        })();

                        const formatHeight = params.height;
                        const formatWidth = params.width;

                        let downloadLink =
                            `{{ route('admin.dam.assets.custom_download', ':id') }}`.replace(':id', this.selectedItem.id) + `?format=${format}&height=${formatHeight}&width=${formatWidth}`;

                        this.selectedItemExtension = this.selectedItem?.extension;
                        this.selectedItemWidth = this.selectedItem?.width ?? 0;
                        this.selectedItemHeight = this.selectedItem?.height ?? 0;

                        this.$refs.assetCustomDownloadModal.close();

                        window.damStartDownload(downloadLink);
                    },
                    downloadItem() {
                        let downloadLink = `{{ route('admin.dam.assets.download', ':id') }}`.replace(':id', this.selectedItem.id);

                        window.damStartDownload(downloadLink);
                    },
                },

            });
        </script>

        <script
            type="text/x-template"
            id="v-rename-asset-template"
        >
            @if (bouncer()->hasPermission('dam.asset.rename'))
                <button class="primary-button"
                    :disabled="isLocked"
                    :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked }"
                    @click="renameItem">
                    <span class="text-xl text-gray-50 icon-dam-rename"></span>
                    <span>@lang('dam::app.admin.dam.asset.edit.button.rename')</span>
                </button>
            @endif
            <div style="position: absolute; width: 0; height: 0; overflow: visible;">
            <x-admin::form
                v-slot="{ meta, errors, handleSubmit }"
                as="div"
                ref="modalForm"
            >
                <form
                    @submit="handleSubmit($event, renameAsset)"
                    ref="assetRenameForm"
                >
                    <x-admin::modal ref="assetRenameModal" @toggle="focusNameInput">
                        <x-slot:header>
                            <p
                                class="text-lg text-gray-800 dark:text-white font-bold"
                            >
                                @lang('dam::app.admin.dam.asset.edit.button.rename')
                            </p>
                        </x-slot>

                        <x-slot:content>
                            {!! view_render_event('unopim.admin.dam.asset.rename.before') !!}

                            <x-admin::form.control-group.control
                                type="hidden"
                                name="id"
                                v-model="selectedItem.id"
                            />

                            <x-admin::form.control-group>
                                <x-admin::form.control-group.label class="required">
                                    @lang('dam::app.admin.dam.asset.edit.file-name')
                                </x-admin::form.control-group.label>

                                <x-admin::form.control-group.control
                                    type="text"
                                    name="file_name"
                                    rules="required"
                                    :value="old('file_name')"
                                    v-model="selectedItem.file_name"
                                    ref="fileName"
                                    :label="trans('dam::app.admin.dam.asset.edit.file-name')"
                                    :placeholder="trans('dam::app.admin.dam.asset.edit.file-name')"
                                />

                                <x-admin::form.control-group.error control-name="file_name" />
                            </x-admin::form.control-group>

                            {!! view_render_event('unopim.admin.dam.asset.rename.after') !!}
                        </x-slot>

                        <x-slot:footer>
                            <div class="flex gap-x-2.5 items-center">
                                <button
                                    type="submit"
                                    class="primary-button"
                                    :disabled="isRenaming"
                                    :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isRenaming }"
                                >
                                    <svg
                                        v-if="isRenaming"
                                        class="align-center inline-block animate-spin h-4 w-4 mr-2 text-white"
                                        xmlns="http://www.w3.org/2000/svg"
                                        fill="none"
                                        aria-hidden="true"
                                        viewBox="0 0 24 24"
                                    >
                                        <circle
                                            class="opacity-25"
                                            cx="12"
                                            cy="12"
                                            r="10"
                                            stroke="currentColor"
                                            stroke-width="4"
                                        ></circle>
                                        <path
                                            class="opacity-75"
                                            fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                        ></path>
                                    </svg>
                                    @lang('dam::app.admin.dam.asset.edit.save-btn')
                                </button>
                            </div>
                        </x-slot>
                    </x-admin::modal>
                </form>
            </x-admin::form>
            </div>

        </script>

        <script type="module">
            app.component('v-rename-asset', {
                template: '#v-rename-asset-template',
                data: function() {
                    return {
                        selectedItem: @json($asset),
                        isLocked: false,
                        onLockChange: null,
                        isRenaming: false,
                    };
                },
                mounted() {
                    this.onLockChange = (locked) => { this.isLocked = !!locked; };
                    this.$emitter.on('dam-asset-action-locked', this.onLockChange);
                },
                unmounted() {
                    if (this.onLockChange) {
                        this.$emitter.off('dam-asset-action-locked', this.onLockChange);
                    }
                },
                methods: {
                    renameItem() {
                        if (this.isLocked) return;
                        this.$refs.assetRenameModal.toggle();
                    },
                    focusNameInput() {
                        this.$nextTick(() => {
                            if (this.$refs.fileName) {
                                this.$refs.fileName.focus();
                            }
                        });
                    },
                    renameAsset(params, {
                        resetForm,
                        setErrors
                    }) {
                        if (this.isRenaming) return;

                        this.isRenaming = true;

                        let formData = new FormData(this.$refs.assetRenameForm);

                        this.$axios.post("{{ route('admin.dam.assets.rename') }}", formData)
                            .then((response) => {
                                this.$refs.assetRenameModal.close();
                                this.$emitter.emit('add-flash', {
                                    type: 'success',
                                    message: response.data.message
                                });

                                resetForm();
                                this.$navigate(window.location.href);
                            })
                            .catch(error => {
                                if (error.response.status == 422) {
                                    setErrors(error.response.data.errors);
                                }

                                this.$emitter.emit('add-flash', {
                                    type: 'error',
                                    message: error.response.data.message
                                });
                            })
                            .finally(() => {
                                this.isRenaming = false;
                            });
                    },
                }
            });
        </script>

        <script
            type="text/x-template"
            id="v-reupload-asset-template"
        >
            @if (bouncer()->hasPermission('dam.asset.re_upload'))
                <input type="file"
                    name="file"
                    id="file-upload"
                    class="hidden"
                    :disabled="isUploading"
                    @change="onFileChange"
                />
                <label
                    for="file-upload"
                    class="primary-button cursor-pointer"
                    :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isUploading }"
                    :aria-disabled="isUploading"
                >
                    <svg
                        v-if="isUploading"
                        class="align-center inline-block animate-spin h-5 w-5 text-gray-50"
                        xmlns="http://www.w3.org/2000/svg"
                        fill="none"
                        aria-hidden="true"
                        viewBox="0 0 24 24"
                    >
                        <circle
                            class="opacity-25"
                            cx="12"
                            cy="12"
                            r="10"
                            stroke="currentColor"
                            stroke-width="4"
                        ></circle>
                        <path
                            class="opacity-75"
                            fill="currentColor"
                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                        ></path>
                    </svg>
                    <span v-else class="text-xl text-gray-50 icon-dam-upload"></span>
                    <span v-if="isUploading">@lang('dam::app.admin.dam.asset.edit.button.re_uploading')</span>
                    <span v-else>@lang('dam::app.admin.dam.asset.edit.button.re_upload')</span>
                </label>

                <button
                    v-if="isUploading"
                    type="button"
                    class="primary-button"
                    @click="cancelUpload"
                >
                    @lang('dam::app.admin.dam.asset.edit.button.cancel')
                </button>
            @endif
        </script>

        <script type="module">
            const reUploadFileTooLargeMsg = @json(trans('dam::app.admin.dam.asset.datagrid.file-too-large', ['size' => \Webkul\DAM\Helpers\AssetHelper::humanReadableSize(\Webkul\DAM\Helpers\AssetHelper::getMaxUploadSizeKb())]));
            const reUploadFailedMsg = @json(trans('dam::app.admin.dam.asset.datagrid.file-upload-failed'));

            app.component('v-reupload-asset', {
                template: '#v-reupload-asset-template',
                data() {
                    return {
                        selectedItem: @json($asset),
                        isUploading: false,
                        abortController: null,
                    };
                },
                methods: {
                    onFileChange(e) {
                        if (this.isUploading) {
                            e.target.value = null;
                            return;
                        }

                        const fileInput = e.target.files;

                        if (fileInput.length > 0) {
                            const formData = new FormData();

                            formData.append('file', fileInput[0]);

                            if (this.selectedItem) {
                                formData.append('asset_id', this.selectedItem.id);
                            }

                            this.handleFileUpload(formData);
                        }

                        e.target.value = null;
                    },

                    cancelUpload() {
                        if (this.abortController) {
                            this.abortController.abort();
                            this.abortController = null;
                        }
                    },

                    handleFileUpload(formData) {
                        this.isUploading = true;
                        this.abortController = new AbortController();
                        this.$emitter.emit('dam-asset-action-locked', true);

                        this.$axios.post("{{ route('admin.dam.assets.re_upload') }}", formData, {
                            headers: {
                                'Content-Type': 'multipart/form-data',
                            },
                            signal: this.abortController.signal,
                        }).then((response) => {

                            if (typeof response.data !== 'object' || response.data === null) {
                                this.$emitter.emit('add-flash', { type: 'error', message: reUploadFileTooLargeMsg });
                                return;
                            }
                            this.$emitter.emit('uploaded-assets', response.data.file);
                            this.$emitter.emit('add-flash', {
                                type: 'success',
                                message: response.data.message
                            });

                            this.$navigate(window.location.href);

                        }).catch((error) => {
                            if (this.$axios.isCancel(error) || error.code === 'ERR_CANCELED') {
                                this.$emitter.emit('add-flash', {
                                    type: 'warning',
                                    message: @json(trans('dam::app.admin.dam.asset.edit.button.re-upload-cancelled')),
                                });
                                return;
                            }
                            const message = error.response?.status === 413
                                ? reUploadFileTooLargeMsg
                                : (error.response?.data?.message ?? reUploadFailedMsg);
                            this.$emitter.emit('add-flash', { type: 'error', message });
                        }).finally(() => {
                            this.isUploading = false;
                            this.abortController = null;
                            this.$emitter.emit('dam-asset-action-locked', false);
                        });
                    }
                }
            });
        </script>

        <script
            type="text/x-template"
            id="v-delete-asset-template"
        >
            @if (bouncer()->hasPermission('dam.asset.destroy'))
                <button class="danger-button"
                    :disabled="isLocked || isDeleting"
                    :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked || isDeleting }"
                    @click="deleteFile">
                    <svg
                        v-if="isDeleting"
                        class="align-center inline-block animate-spin h-5 w-5 text-white"
                        xmlns="http://www.w3.org/2000/svg"
                        fill="none"
                        aria-hidden="true"
                        viewBox="0 0 24 24"
                    >
                        <circle
                            class="opacity-25"
                            cx="12"
                            cy="12"
                            r="10"
                            stroke="currentColor"
                            stroke-width="4"
                        ></circle>
                        <path
                            class="opacity-75"
                            fill="currentColor"
                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                        ></path>
                    </svg>
                    <span v-else class="text-xl text-gray-50 icon-dam-delete"></span>
                    <span>@lang('dam::app.admin.dam.asset.edit.button.delete')</span>
                </button>
            @endif
        </script>

        <script type="text/x-template" id="v-share-asset-button-template">
            @if (bouncer()->hasPermission('dam.asset.share'))
            <button
                type="button"
                class="transparent-button"
                :disabled="isLocked"
                :class="{ 'opacity-60 pointer-events-none cursor-not-allowed': isLocked }"
                @click="openShare"
            >
                <span class="text-xl icon-dam-link" style="color: inherit;"></span>
                <span>@lang('dam::app.admin.dam.asset.edit.button.share')</span>
            </button>
            @endif
        </script>

        <script type="module">
            app.component('v-share-asset-button', {
                template: '#v-share-asset-button-template',
                props: {
                    assetId: { type: Number, required: true },
                },
                data() {
                    return {
                        currentAssetId: this.assetId,
                        isLocked: false,
                        onLockChange: null,
                        onAssetChange: null,
                    };
                },
                mounted() {
                    this.onLockChange = (locked) => { this.isLocked = !!locked; };
                    this.onAssetChange = (data) => {
                        if (data.asset?.id) {
                            this.currentAssetId = Number(data.asset.id);
                        }
                    };
                    this.$emitter.on('dam-asset-action-locked', this.onLockChange);
                    this.$emitter.on('dam-asset-changed', this.onAssetChange);
                },
                beforeUnmount() {
                    if (this.onLockChange) {
                        this.$emitter.off('dam-asset-action-locked', this.onLockChange);
                    }
                    if (this.onAssetChange) {
                        this.$emitter.off('dam-asset-changed', this.onAssetChange);
                    }
                },
                unmounted() {
                    if (this.onLockChange) {
                        this.$emitter.off('dam-asset-action-locked', this.onLockChange);
                    }
                },
                methods: {
                    openShare() {
                        if (this.isLocked) return;
                        this.$emitter.emit('open-share-modal', {
                            targetType: 'asset',
                            targetId: this.currentAssetId,
                        });
                    },
                },
            });
        </script>

        @include('dam::share.components.share-link-modal')

        @include('dam::share.components.zoomable-image')

        <script type="module">
            app.component('v-delete-asset', {
                template: '#v-delete-asset-template',
                data() {
                    return {
                        selectedItem: @json($asset),
                        isLocked: false,
                        onLockChange: null,
                        isDeleting: false,
                    };
                },
                mounted() {
                    this.onLockChange = (locked) => { this.isLocked = !!locked; };
                    this.$emitter.on('dam-asset-action-locked', this.onLockChange);
                },
                unmounted() {
                    if (this.onLockChange) {
                        this.$emitter.off('dam-asset-action-locked', this.onLockChange);
                    }
                },
                methods: {
                    deleteFile() {
                        if (this.isLocked || this.isDeleting) return;
                        this.$emitter.emit('open-delete-modal', {
                            agree: () => {
                                this.isDeleting = true;

                                this.$axios.delete(
                                        `{{ route('admin.dam.assets.destroy', ':id') }}`.replace(':id', this.selectedItem.id)
                                    )
                                    .then(response => {
                                        this.$emitter.emit('add-flash', {
                                            type: 'success',
                                            message: response.data.message
                                        });

                                        this.$navigate("{{ route('admin.dam.assets.index') }}");
                                    })
                                    .catch((error) => {
                                        this.$emitter.emit('add-flash', {
                                            type: 'error',
                                            message: error.response.data.message
                                        });
                                    })
                                    .finally(() => {
                                        this.isDeleting = false;
                                    });
                            }
                        });

                        this.closeContextMenu();
                    },
                    closeContextMenu() {
                        this.showContextMenuFlag = false;
                        document.removeEventListener('click', this.closeContextMenu);
                    },
                }
            });
        </script>

    @endPushOnce

    </x-admin::layouts.with-history.asset>
