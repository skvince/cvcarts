(function () {
    'use strict';

    var root = document.documentElement;
    var scope = root.getAttribute('data-theme-scope');
    var storageKey = scope === 'admin'
        ? 'cvcarts_admin_theme'
        : (scope === 'student' ? 'cvcarts_student_theme' : null);

    function currentTheme() {
        return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    }

    function updateToggle(theme) {
        document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
            var isDark = theme === 'dark';
            var icon = button.querySelector('i');
            button.setAttribute('aria-label', isDark ? 'Switch to light mode' : 'Switch to dark mode');
            button.setAttribute('title', isDark ? 'Switch to light mode' : 'Switch to dark mode');
            button.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            if (icon) {
                icon.className = isDark ? 'bi bi-moon-stars-fill' : 'bi bi-sun-fill';
            }
        });
    }

    function setTheme(theme, persist) {
        if (!storageKey || (theme !== 'light' && theme !== 'dark')) {
            return;
        }
        root.setAttribute('data-theme', theme);
        updateToggle(theme);

        if (persist) {
            try {
                window.localStorage.setItem(storageKey, theme);
            } catch (error) {
                console.warn('CVCarts could not save the appearance preference in this browser.', error);
            }
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (target instanceof Element && target.closest('[data-theme-toggle]')) {
            setTheme(currentTheme() === 'dark' ? 'light' : 'dark', true);
        }
    });

    window.addEventListener('storage', function (event) {
        if (storageKey && event.key === storageKey) {
            setTheme(event.newValue === 'dark' ? 'dark' : 'light', false);
        }
    });

    if (!storageKey) {
        root.setAttribute('data-theme', 'light');
    }
    updateToggle(currentTheme());
}());
