/*
 * @copyright (c) 2024.
 * @author            Alan Fuller (support@fullworks)
 * @licence           GPL V3 https://www.gnu.org/licenses/gpl-3.0.en.html
 * @link                  https://fullworks.net
 *
 * This file is part of Fullworks Anti Spam.
 *
 *     Fullworks Anti Spam is free software: you can redistribute it and/or modify
 *     it under the terms of the GNU General Public License as published by
 *     the Free Software Foundation, either version 3 of the License, or
 *     (at your option) any later version.
 *
 *     Fullworks Anti Spam is distributed in the hope that it will be useful,
 *     but WITHOUT ANY WARRANTY; without even the implied warranty of
 *     MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *     GNU General Public License for more details.
 *
 *     You should have received a copy of the GNU General Public License
 *     along with   Fullworks Anti Spam.  https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 *
 */
const fas_forms = FullworksAntiSpamFELO.form_selectors;
let activityTimer;
let sustainedActivity = false;
let honeyInputAdded = false;

(function ($) {
    'use strict';

    // Function to detect if the page was accessed via the back button
    const isBackAction = () => {
        return history.state && history.state.isBackAction;
    };

    // Function to mark that the current state is not a back action
    const markAsNotBackAction = () => {
        if (!history.state || !history.state.isBackAction) {
            history.replaceState({ isBackAction: false }, document.title, location.href);
        }
    };

    // Function to mark the state as a back action
    const markAsBackAction = () => {
        history.pushState({ isBackAction: true }, document.title, location.href);
    };

    // Mark the current state as not a back action on page load
    $(window).on('load', markAsNotBackAction);

    /** anti spam fields */
    $(function () {
        let keys = null;      // last fwas_get_keys response: name/value, plus token_name/token (AS-114)
        let keysAt = 0;       // when it arrived, for refreshing the token
        let fetching = false;

        const setField = (form, name, value) => {
            let $input = $(form).find(`input[name='${name}']`);
            if (!$input.length) {
                $input = $("<input type='hidden' />").attr('name', name);
                $(form).prepend($input);
            }
            $input.val(value);
        };
        const placeKeys = () => {
            $(fas_forms).each(function () {
                setField(this, keys.name, keys.value);
                if (keys.token_name) {
                    setField(this, keys.token_name, keys.token);
                }
            });
        };
        const fetchKeys = () => {
            if (fetching) {
                return;
            }
            fetching = true;
            $.ajax({
                url: FullworksAntiSpamFELO.ajax_url,
                type: 'POST',
                dataType: 'json',
                data: { action: "fwas_get_keys" },
                success: function (response) {
                    keys = response;
                    keysAt = Date.now();
                    placeKeys();
                    honeyInputAdded = true;
                },
                complete: function () {
                    fetching = false;
                }
            });
        };
        const addHoneyInput = () => {
            if (keys) {
                placeKeys();   // a form added after load gets the fields too
            } else if (sustainedActivity || isBackAction()) {
                fetchKeys();
            }
        };
        // A token is single use: after a submit (an AJAX form may be resubmitted after a
        // validation error without reloading), and when a long-idle tab is used again, get a new one.
        const refreshKeys = () => {
            if (keys) {
                fetchKeys();
            }
        };
        document.addEventListener('submit', function (event) {
            if ($(event.target).is(fas_forms)) {
                setTimeout(refreshKeys, 3000);
            }
        }, true);
        document.addEventListener('visibilitychange', function () {
            if ('visible' === document.visibilityState && Date.now() - keysAt > 30 * 60 * 1000) {
                refreshKeys();
            }
        });
        setInterval(refreshKeys, 30 * 60 * 1000);
        const detectActivity = () => {
            if (!sustainedActivity) {
                clearTimeout(activityTimer);
                activityTimer = setTimeout(() => {
                    sustainedActivity = true;
                    addHoneyInput();
                }, 1000); // wait for 1 seconds of sustained activity
            }
        };
        $(document).on('mousemove keypress', detectActivity);
        // Adding 'focus' event to catch Tab key navigation
        $(document).on('focus', 'input, select, textarea, button, a', detectActivity);
        // Mutation observer to ensure the form keeps the honeyinput field
        let observerQueued = false;
        const mutationObserver = new MutationObserver(() => {
            if (!observerQueued) {
                observerQueued = true;
                requestAnimationFrame(() => {
                    observerQueued = false;
                    addHoneyInput();
                });
            }
        });
        mutationObserver.observe(document.body, { childList: true, subtree: true });

        // Mark the current state as a back action before the page unloads
        window.addEventListener('pagehide', markAsBackAction);

        // Handle page restoration from back/forward cache
        window.addEventListener('pageshow', function(event) {
            if (event.persisted) {
                // Restored from bfcache: the token on the page may already have been used
                keys ? refreshKeys() : addHoneyInput();
            }
        });
    });
})(jQuery);