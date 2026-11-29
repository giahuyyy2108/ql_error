(function ($) {
    'use strict';

    var meta = document.querySelector('meta[name="csrf-token"]');
    var baseInput = document.getElementById('ULocal');
    if (!$ || !meta || !meta.content || !baseInput) {
        return;
    }

    var base = new URL(baseInput.value, window.location.href);
    if (base.origin !== window.location.origin) {
        return;
    }
    var basePath = base.pathname.replace(/\/?$/, '/');

    $.ajaxPrefilter(function (options, originalOptions, xhr) {
        var target;
        try {
            target = new URL(options.url || window.location.href, window.location.href);
        } catch (error) {
            return;
        }
        if (!options.crossDomain && target.origin === base.origin && target.pathname.indexOf(basePath) === 0) {
            xhr.setRequestHeader('X-CSRF-Token', meta.content);
        }
    });
})(window.jQuery);
