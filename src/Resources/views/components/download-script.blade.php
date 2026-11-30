@pushOnce('scripts')
<script type="module">
    /**
     * Saves a server download without navigating the page. A top-level navigation
     * (location.href, or window.open into the same tab) keeps the tab in its loading state
     * until the server answers, which looks like a reload; a download link streams
     * the file straight to disk, so a large ZIP is never held in memory.
     */
    window.damStartDownload = function (url) {
        const link = document.createElement('a');

        link.href = url;
        link.setAttribute('download', '');
        link.style.display = 'none';

        document.body.appendChild(link);
        link.click();
        link.remove();
    };
</script>
@endPushOnce
