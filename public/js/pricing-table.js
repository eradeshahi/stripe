/*
 * Embeds a hosted pricing table:
 *   <script async src="https://billing.example.com/js/pricing-table.js"
 *           data-pricing-table-id="prctbl_..." data-public-token="..."></script>
 * The table is rendered in an iframe right where the script tag is and resizes itself to its content.
 */
(function () {
    var script = document.currentScript;

    if (!script) {
        return;
    }

    var token = script.getAttribute('data-public-token');

    if (!token || !/^[A-Za-z0-9]{32}$/.test(token)) {
        console.error('pricing-table.js: data-public-token is missing or invalid.');
        return;
    }

    var origin = new URL(script.src, window.location.href).origin;
    var frame = document.createElement('iframe');

    frame.src = origin + '/pricing-table/' + token;
    frame.title = 'Pricing table';
    frame.setAttribute('data-pricing-table-id', script.getAttribute('data-pricing-table-id') || '');
    frame.setAttribute('loading', 'lazy');
    frame.style.cssText = 'width:100%;border:0;display:block;min-height:320px;color-scheme:normal';
    script.parentNode.insertBefore(frame, script.nextSibling);

    window.addEventListener('message', function (event) {
        if (event.origin !== origin || event.source !== frame.contentWindow || !event.data || event.data.type !== 'pricing-table:resize') {
            return;
        }

        var height = Number(event.data.height);

        if (isFinite(height) && height > 0) {
            frame.style.height = Math.ceil(height) + 'px';
        }
    });
})();
