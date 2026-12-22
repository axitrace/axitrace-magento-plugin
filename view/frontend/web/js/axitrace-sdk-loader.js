/**
 * RequireJS helper for a Luma component that wants to send its own events once the
 * AxiTrace SDK is ready.
 *
 * Usage:
 *   require(['axitraceSdkLoader'], function (axitrace) {
 *       axitrace.whenReady(function (sdk) { sdk.track('custom', { ... }); });
 *   });
 *
 * The callback never runs when the SDK is blocked, and an error in it is reported in
 * the console instead of breaking the component.
 */
define([], function () {
    'use strict';

    function call(callback) {
        try {
            callback(window.axitrace);
        } catch (e) {
            window.console.warn('AxiTrace: whenReady callback failed', e);
        }
    }

    return {
        whenReady: function (callback) {
            if (typeof callback !== 'function') {
                return;
            }
            if (window.axitrace) {
                call(callback);
                return;
            }
            window.addEventListener('axitrace:ready', function () {
                call(callback);
            }, { once: true });
        }
    };
});
