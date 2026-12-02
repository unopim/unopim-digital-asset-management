@pushOnce('scripts')
<script type="module">
    window.damStartDownload = function (url) {
        const link = document.createElement('a');

        link.href = url;
        link.setAttribute('download', '');
        link.style.display = 'none';

        document.body.appendChild(link);
        link.click();
        link.remove();
    };

    window.damDownloadChecked = function (vm, url, fallbackMessage = "@lang('dam::app.admin.dam.asset.datagrid.not-found-to-download')") {
        const checkUrl = new URL(url, window.location.origin);

        checkUrl.searchParams.set('check', '1');

        vm.$axios.get(checkUrl.toString(), { headers: { Accept: 'application/json' } })
            .then(() => window.damStartDownload(url))
            .catch(e => vm.$emitter.emit('add-flash', {
                type: e?.response?.status === 422 ? 'warning' : 'error',
                message: e?.response?.data?.message || fallbackMessage,
            }));
    };

    window.damDownloadAsset = function (vm, id) {
        window.damDownloadChecked(vm, `{{ route('admin.dam.assets.download', ':id') }}`.replace(':id', id));
    };
</script>
@endPushOnce
