/**
 * Sidövergångar (CSS @view-transition i app.css).
 *
 * Laddas i <head> så att hanteraren finns innan sidan visas. Kan webbläsaren
 * inte göra övergången blir det ett vanligt sidbyte, och felet behöver inte
 * hamna i konsolen.
 */
(function () {
    'use strict';

    function quietTransition(event) {
        var transition = event.viewTransition;

        if (!transition) {
            return;
        }

        transition.ready.catch(function () {});
        transition.finished.catch(function () {});
        transition.updateCallbackDone.catch(function () {});
    }

    window.addEventListener('pageswap', quietTransition);
    window.addEventListener('pagereveal', quietTransition);
})();
