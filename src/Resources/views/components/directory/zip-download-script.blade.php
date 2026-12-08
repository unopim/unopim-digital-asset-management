@include('dam::components.download-script')

@pushOnce('scripts')
<script type="module">
    window.damDownloadDirectoryZip = function (vm, directoryId) {
        window.damDownloadChecked(
            vm,
            `{{ route('admin.dam.directory.zip_download', ':id') }}`.replace(':id', directoryId),
            "@lang('dam::app.admin.dam.index.directory.failed-download-directory')",
        );
    };
</script>
@endPushOnce
