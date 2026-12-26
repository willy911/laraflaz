(function () {
    'use strict';

    var STYLES_ID = 'analytics-widget-styles';
    var BUTTON_ID = 'analysis-widget-button';
    var MODAL_ID = 'analysis-modal';
    var ANALYTICS_URL = '/analytics-data';

    var STYLES = [
        '.analysis-widget-button {',
        '    position: fixed;',
        '    top: 48%;',
        '    right: 0;',
        '    transform: translateY(-50%);',
        '    z-index: 9999;',
        '    margin: 0;',
        '    padding: 15px 8px;',
        '    min-height: 120px;',
        '    border: 0;',
        '    border-radius: 25px 0 0 25px;',
        '    background: linear-gradient(135deg, #6879EF, #5a6ad8);',
        '    color: #ffffff;',
        '    box-shadow: -2px 2px 15px rgba(104, 121, 239, 0.3);',
        '    font-family: Arial, Helvetica, sans-serif;',
        '    font-size: 11px;',
        '    font-weight: bold;',
        '    line-height: 1;',
        '    letter-spacing: 1px;',
        '    writing-mode: vertical-lr;',
        '    text-orientation: mixed;',
        '    display: flex;',
        '    align-items: center;',
        '    justify-content: center;',
        '    cursor: pointer;',
        '    user-select: none;',
        '    -webkit-user-select: none;',
        '    -webkit-appearance: none;',
        '    appearance: none;',
        '    transition: transform 0.3s ease, box-shadow 0.3s ease, background 0.3s ease;',
        '}',
        '.analysis-widget-button:hover {',
        '    background: linear-gradient(135deg, #5a6ad8, #4c5bc9);',
        '    transform: translateY(-50%) translateX(-5px);',
        '    box-shadow: -4px 4px 20px rgba(104, 121, 239, 0.4);',
        '}',
        '.analysis-widget-button:focus-visible {',
        '    outline: 2px solid #4c5bc9;',
        '    outline-offset: 2px;',
        '}',
        '.analysis-modal {',
        '    position: fixed;',
        '    inset: 0;',
        '    z-index: 10000;',
        '    background: rgba(0, 0, 0, 0.6);',
        '    -webkit-backdrop-filter: blur(5px);',
        '    backdrop-filter: blur(5px);',
        '}',
        '.analysis-modal[hidden] {',
        '    display: none;',
        '}',
        '.analysis-modal__panel {',
        '    position: absolute;',
        '    top: 10%;',
        '    left: 0;',
        '    width: 100%;',
        '    height: 90%;',
        '    display: flex;',
        '    flex-direction: column;',
        '    overflow: hidden;',
        '    background: #ffffff;',
        '    border-radius: 20px 20px 0 0;',
        '    box-shadow: 0 -10px 40px rgba(0, 0, 0, 0.3);',
        '    animation: analysis-widget-slide-up 0.3s ease-out;',
        '}',
        '.analysis-modal__close {',
        '    position: absolute;',
        '    top: 15px;',
        '    right: 20px;',
        '    z-index: 10001;',
        '    width: 35px;',
        '    height: 35px;',
        '    margin: 0;',
        '    padding: 0;',
        '    border: 0;',
        '    border-radius: 50%;',
        '    background: #6879EF;',
        '    color: #ffffff;',
        '    font-family: Arial, Helvetica, sans-serif;',
        '    font-size: 24px;',
        '    font-weight: bold;',
        '    line-height: 1;',
        '    display: flex;',
        '    align-items: center;',
        '    justify-content: center;',
        '    cursor: pointer;',
        '    box-shadow: 0 2px 5px rgba(0, 0, 0, 0.3);',
        '    transition: background 0.2s ease;',
        '    -webkit-appearance: none;',
        '    appearance: none;',
        '}',
        '.analysis-modal__close:hover {',
        '    background: #4c5bc9;',
        '}',
        '.analysis-modal__close:focus-visible {',
        '    outline: 2px solid #4c5bc9;',
        '    outline-offset: 2px;',
        '}',
        '.analysis-modal__body {',
        '    position: relative;',
        '    flex: 1;',
        '    width: 100%;',
        '    height: 100%;',
        '    background: #f5f5f5;',
        '}',
        '.analysis-modal__iframe {',
        '    display: block;',
        '    width: 100%;',
        '    height: 100%;',
        '    border: 0;',
        '    background: #ffffff;',
        '}',
        '.analysis-modal__loading {',
        '    position: absolute;',
        '    top: 50%;',
        '    left: 50%;',
        '    z-index: 2;',
        '    transform: translate(-50%, -50%);',
        '    text-align: center;',
        '    font-family: Arial, Helvetica, sans-serif;',
        '    color: #6879EF;',
        '}',
        '.analysis-modal__loading[hidden] {',
        '    display: none;',
        '}',
        '.analysis-modal__spinner {',
        '    width: 40px;',
        '    height: 40px;',
        '    margin: 0 auto 10px;',
        '    border: 4px solid #f3f3f3;',
        '    border-top-color: #6879EF;',
        '    border-radius: 50%;',
        '    animation: analysis-widget-spin 1s linear infinite;',
        '}',
        '@keyframes analysis-widget-spin {',
        '    0% { transform: rotate(0deg); }',
        '    100% { transform: rotate(360deg); }',
        '}',
        '@keyframes analysis-widget-slide-up {',
        '    from { transform: translateY(100%); opacity: 0; }',
        '    to { transform: translateY(0); opacity: 1; }',
        '}',
        '@media (prefers-reduced-motion: reduce) {',
        '    .analysis-modal__panel { animation: none; }',
        '    .analysis-widget-button { transition: none; }',
        '}'
    ].join('\n');

    function injectStyles() {
        if (document.getElementById(STYLES_ID)) {
            return;
        }
        var style = document.createElement('style');
        style.id = STYLES_ID;
        style.textContent = STYLES;
        (document.head || document.documentElement).appendChild(style);
    }

    function createWidget() {
        var isModalOpen = false;
        var previousBodyOverflow = '';
        var iframeRequested = false;
        var iframe = null;
        var loadingEl = null;
        var panelBody = null;

        // Floating tab button: native <button> so Enter/Space work out of the box.
        var widgetButton = document.createElement('button');
        widgetButton.type = 'button';
        widgetButton.id = BUTTON_ID;
        widgetButton.className = 'analysis-widget-button';
        widgetButton.setAttribute('aria-label', 'Buka monitor layanan');
        widgetButton.setAttribute('aria-haspopup', 'dialog');
        widgetButton.setAttribute('aria-controls', MODAL_ID);
        widgetButton.textContent = 'MONITOR LAYANAN';

        // Backdrop modal.
        var modal = document.createElement('div');
        modal.id = MODAL_ID;
        modal.className = 'analysis-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-label', 'Monitor Layanan');
        modal.hidden = true;

        // Slide-up panel filling 90% height from top: 10%.
        var panel = document.createElement('div');
        panel.className = 'analysis-modal__panel';

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'analysis-modal__close';
        closeBtn.setAttribute('aria-label', 'Tutup monitor layanan');
        closeBtn.textContent = '\u00D7';

        panelBody = document.createElement('div');
        panelBody.className = 'analysis-modal__body';

        // Loading indicator (shown until the iframe finishes loading).
        loadingEl = document.createElement('div');
        loadingEl.className = 'analysis-modal__loading';
        loadingEl.setAttribute('role', 'status');
        loadingEl.setAttribute('aria-live', 'polite');

        var spinner = document.createElement('div');
        spinner.className = 'analysis-modal__spinner';
        spinner.setAttribute('aria-hidden', 'true');

        var loadingText = document.createElement('div');
        loadingText.textContent = 'Memuat data analisis...';

        loadingEl.appendChild(spinner);
        loadingEl.appendChild(loadingText);

        panelBody.appendChild(loadingEl);
        panel.appendChild(closeBtn);
        panel.appendChild(panelBody);
        modal.appendChild(panel);

        function createIframe() {
            var frame = document.createElement('iframe');
            frame.className = 'analysis-modal__iframe';
            frame.title = 'Monitor Layanan';
            frame.addEventListener('load', function () {
                loadingEl.hidden = true;
            });
            return frame;
        }

        function openModal() {
            if (isModalOpen) {
                return;
            }
            isModalOpen = true;

            previousBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            modal.hidden = false;

            // Lazy-load the analytics page only on first open, then keep the iframe.
            if (!iframeRequested) {
                iframeRequested = true;
                loadingEl.hidden = false;
                iframe = createIframe();
                iframe.src = ANALYTICS_URL;
                panelBody.insertBefore(iframe, loadingEl);
            }

            closeBtn.focus();
            if (document.activeElement !== closeBtn && typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(function () {
                    if (isModalOpen) {
                        closeBtn.focus();
                    }
                });
            }
        }

        function closeModal() {
            if (!isModalOpen) {
                return;
            }
            isModalOpen = false;
            modal.hidden = true;
            document.body.style.overflow = previousBodyOverflow;
            previousBodyOverflow = '';
            widgetButton.focus();
        }

        widgetButton.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            openModal();
        });

        closeBtn.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            closeModal();
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModal();
            }
        });

        document.addEventListener('keydown', function (event) {
            if ((event.key === 'Escape' || event.key === 'Esc') && isModalOpen) {
                event.preventDefault();
                closeModal();
            }
        });

        document.body.appendChild(widgetButton);
        document.body.appendChild(modal);
    }

    function init() {
        // Never render inside an iframe (e.g. nested /analytics-data preview).
        try {
            if (window.top !== window.self) {
                return;
            }
        } catch (error) {
            return;
        }

        // Guard against duplicate mounts.
        if (document.getElementById(BUTTON_ID) || document.getElementById(MODAL_ID)) {
            return;
        }

        injectStyles();
        createWidget();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
