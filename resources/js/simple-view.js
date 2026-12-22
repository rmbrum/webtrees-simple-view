// Simple view: text size buttons, a "Back" button and a full-size document viewer.
(function () {
    'use strict';

    var key = 'simple-view-font';
    var step = 0;
    try { step = parseFloat(localStorage.getItem(key) || '0') || 0; } catch (e) { /* private mode */ }

    function applyFont() {
        document.documentElement.style.fontSize = (100 + step * 12.5) + '%';
    }

    document.querySelectorAll('[data-font]').forEach(function (button) {
        button.addEventListener('click', function () {
            step = Math.max(-2, Math.min(6, step + Number(button.getAttribute('data-font'))));
            try { localStorage.setItem(key, String(step)); } catch (e) { /* private mode */ }
            applyFont();
        });
    });

    document.querySelectorAll('[data-back]').forEach(function (button) {
        button.addEventListener('click', function () {
            var cameFromHere = document.referrer !== '' && new URL(document.referrer).origin === location.origin;
            if (cameFromHere && history.length > 1) {
                history.back();
            } else {
                location.href = button.getAttribute('data-back');
            }
        });
    });

    var viewer = document.querySelector('dialog.viewer');
    if (!viewer || typeof viewer.showModal !== 'function') {
        return; // Old browser: links open the image itself.
    }
    var frame = viewer.querySelector('.viewer-image');
    var image = frame.querySelector('img');
    var panel = viewer.querySelector('.viewer-text');
    var toggle = viewer.querySelector('.toggle-text');

    function showText(visible) {
        panel.hidden = !visible;
        toggle.textContent = toggle.getAttribute(visible ? 'data-hide' : 'data-show');
    }

    document.querySelectorAll('a[data-viewer]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            frame.classList.remove('zoomed');
            image.src = link.href;
            image.alt = link.querySelector('img') ? link.querySelector('img').alt : '';

            // The transcription, if the document has one, is shown beside the image.
            var figure = link.closest('figure');
            var text = figure ? figure.querySelector('.transcription') : null;
            panel.querySelector('div').innerHTML = text ? text.innerHTML : '';
            toggle.hidden = !text;
            showText(!!text);

            viewer.showModal();
        });
    });

    toggle.addEventListener('click', function () { showText(panel.hidden); });

    image.addEventListener('click', function (event) {
        // Measure where the click was before zooming, then centre that point.
        var box = image.getBoundingClientRect();
        var x = (event.clientX - box.left) / box.width;
        var y = (event.clientY - box.top) / box.height;
        if (frame.classList.toggle('zoomed')) {
            frame.scrollLeft = x * image.offsetWidth - frame.clientWidth / 2;
            frame.scrollTop = y * image.offsetHeight - frame.clientHeight / 2;
        }
    });

    viewer.querySelector('.close').addEventListener('click', function () { viewer.close(); });
    viewer.addEventListener('close', function () { image.removeAttribute('src'); });
}());
