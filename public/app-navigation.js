(() => {
    if (!document.documentElement.classList.contains('standalone-app')) {
        return;
    }

    const backLink = document.querySelector('[data-app-back]');
    const forwardButton = document.querySelector('[data-app-forward]');

    function canGoBack() {
        if (window.navigation?.currentEntry) {
            return window.navigation.canGoBack;
        }

        return window.history.length > 1
            && document.referrer !== ''
            && new URL(document.referrer).origin === window.location.origin;
    }

    function updateControls() {
        if (!canGoBack() && backLink.href === window.location.href) {
            backLink.setAttribute('aria-disabled', 'true');
        } else {
            backLink.removeAttribute('aria-disabled');
        }
        if (forwardButton) {
            forwardButton.hidden = !window.navigation?.canGoForward;
        }
    }

    backLink.addEventListener('click', event => {
        if (backLink.getAttribute('aria-disabled') === 'true') {
            event.preventDefault();
            return;
        }
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();
        if (canGoBack()) {
            window.history.back();
        } else {
            window.location.replace(backLink.href);
        }
    });

    forwardButton?.addEventListener('click', () => {
        if (window.navigation?.canGoForward) {
            forwardButton.closest('.site-menu').open = false;
            window.history.forward();
        }
    });

    window.addEventListener('pageshow', updateControls);
    window.navigation?.addEventListener('currententrychange', updateControls);
    updateControls();
})();
