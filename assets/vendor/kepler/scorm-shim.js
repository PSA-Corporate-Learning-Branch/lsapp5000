/**
 * KeplerLMS SCORM 1.2 API Shim
 *
 * Provides the window.API object that SCORM 1.2 content expects.
 * Communicates with the KeplerLMS backend to persist data.
 *
 * Usage:
 *   This script should be included BEFORE the SCORM content loads.
 *   Set window.KEPLER_SCORM_CONFIG before including this script:
 *
 *   <script>
 *   window.KEPLER_SCORM_CONFIG = {
 *       apiUrl: '/keplerlms/scorm_api.php',
 *       enrollmentId: 123
 *   };
 *   </script>
 *   <script src="/keplerlms/assets/scorm-shim.js"></script>
 */

(function() {
    'use strict';

    // Configuration
    var config = window.KEPLER_SCORM_CONFIG || {};
    var apiUrl = config.apiUrl || '/keplerlms/scorm_api.php';
    var enrollmentId = config.enrollmentId || 0;
    var debug = config.debug || false;

    // State
    var initialized = false;
    var finished = false;
    var lastError = 0;
    var dataCache = {};
    var dirty = {};
    var commitQueue = [];
    var commitPending = false;

    // SCORM 1.2 Error Codes
    var ERROR_CODES = {
        0: 'No Error',
        101: 'General Exception',
        201: 'Invalid argument error',
        202: 'Element cannot have children',
        203: 'Element not an array - cannot have count',
        301: 'Not initialized',
        401: 'Not implemented error',
        402: 'Invalid set value, element is a keyword',
        403: 'Element is read only',
        404: 'Element is write only',
        405: 'Incorrect Data Type'
    };

    // Logging helper
    function log(msg, data) {
        if (debug) {
            console.log('[KeplerSCORM] ' + msg, data || '');
        }
    }

    // Synchronous XHR (required for SCORM API compatibility)
    function syncRequest(action, params) {
        params = params || {};
        params.action = action;
        params.enrollment_id = enrollmentId;

        var xhr = new XMLHttpRequest();
        xhr.open('POST', apiUrl, false); // Synchronous
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');

        var body = [];
        for (var key in params) {
            if (params.hasOwnProperty(key)) {
                body.push(encodeURIComponent(key) + '=' + encodeURIComponent(params[key]));
            }
        }

        try {
            xhr.send(body.join('&'));
            if (xhr.status === 200) {
                return JSON.parse(xhr.responseText);
            }
        } catch (e) {
            log('Request error:', e);
        }

        return { success: false, error: 'Request failed' };
    }

    // Async request for non-blocking operations
    function asyncRequest(action, params, callback) {
        params = params || {};
        params.action = action;
        params.enrollment_id = enrollmentId;

        var xhr = new XMLHttpRequest();
        xhr.open('POST', apiUrl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');

        var body = [];
        for (var key in params) {
            if (params.hasOwnProperty(key)) {
                body.push(encodeURIComponent(key) + '=' + encodeURIComponent(params[key]));
            }
        }

        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4) {
                var result = { success: false };
                if (xhr.status === 200) {
                    try {
                        result = JSON.parse(xhr.responseText);
                    } catch (e) {}
                }
                if (callback) callback(result);
            }
        };

        xhr.send(body.join('&'));
    }

    // Queue and process commits asynchronously
    function queueCommit() {
        if (commitPending) return;

        var dirtyKeys = Object.keys(dirty);
        if (dirtyKeys.length === 0) return;

        commitPending = true;

        // Send each dirty value
        var pending = dirtyKeys.length;
        dirtyKeys.forEach(function(key) {
            asyncRequest('setValue', {
                element: key,
                value: dataCache[key]
            }, function() {
                pending--;
                delete dirty[key];
                if (pending === 0) {
                    commitPending = false;
                    // Process any new dirty values
                    if (Object.keys(dirty).length > 0) {
                        queueCommit();
                    }
                }
            });
        });
    }

    // SCORM 1.2 API Implementation
    var API = {
        /**
         * LMSInitialize - Initialize the SCORM session
         */
        LMSInitialize: function(param) {
            log('LMSInitialize', param);

            if (initialized) {
                lastError = 101;
                return 'false';
            }

            if (!enrollmentId) {
                log('No enrollment ID configured');
                lastError = 101;
                return 'false';
            }

            // Fetch initial data from server
            var result = syncRequest('initialize');

            if (result.success && result.data) {
                dataCache = result.data;
                initialized = true;
                finished = false;
                lastError = 0;
                log('Initialized with data:', dataCache);
                return 'true';
            }

            lastError = 101;
            return 'false';
        },

        /**
         * LMSFinish - End the SCORM session
         */
        LMSFinish: function(param) {
            log('LMSFinish', param);

            if (!initialized) {
                lastError = 301;
                return 'false';
            }

            if (finished) {
                lastError = 101;
                return 'false';
            }

            // Send any pending data synchronously
            var dirtyKeys = Object.keys(dirty);
            dirtyKeys.forEach(function(key) {
                syncRequest('setValue', {
                    element: key,
                    value: dataCache[key]
                });
            });
            dirty = {};

            // Call finish
            syncRequest('finish');

            finished = true;
            initialized = false;
            lastError = 0;
            return 'true';
        },

        /**
         * LMSGetValue - Get a SCORM data element
         */
        LMSGetValue: function(element) {
            log('LMSGetValue', element);

            if (!initialized) {
                lastError = 301;
                return '';
            }

            // Check cache first
            if (dataCache.hasOwnProperty(element)) {
                lastError = 0;
                return dataCache[element];
            }

            // Handle _count and _children elements
            if (element.indexOf('_count') !== -1 || element.indexOf('_children') !== -1) {
                lastError = 0;
                return '';
            }

            // Fetch from server for unknown elements
            var result = syncRequest('getValue', { element: element });

            if (result.success) {
                dataCache[element] = result.value;
                lastError = 0;
                return result.value;
            }

            lastError = 201;
            return '';
        },

        /**
         * LMSSetValue - Set a SCORM data element
         */
        LMSSetValue: function(element, value) {
            log('LMSSetValue', element + ' = ' + value);

            if (!initialized) {
                lastError = 301;
                return 'false';
            }

            // Check for read-only elements
            var readOnly = [
                'cmi.core.student_id',
                'cmi.core.student_name',
                'cmi.core.credit',
                'cmi.core.entry',
                'cmi.core.total_time',
                'cmi.core.lesson_mode'
            ];

            if (readOnly.indexOf(element) !== -1) {
                lastError = 403;
                return 'false';
            }

            // Validate and store
            dataCache[element] = value;
            dirty[element] = true;
            lastError = 0;

            // For critical elements (status, score), send immediately
            var criticalElements = [
                'cmi.core.lesson_status',
                'cmi.core.score.raw',
                'cmi.core.score.min',
                'cmi.core.score.max'
            ];

            if (criticalElements.indexOf(element) !== -1) {
                syncRequest('setValue', {
                    element: element,
                    value: value
                });
                delete dirty[element];
            }

            return 'true';
        },

        /**
         * LMSCommit - Persist data to server
         */
        LMSCommit: function(param) {
            log('LMSCommit', param);

            if (!initialized) {
                lastError = 301;
                return 'false';
            }

            // Send dirty values
            var dirtyKeys = Object.keys(dirty);
            dirtyKeys.forEach(function(key) {
                syncRequest('setValue', {
                    element: key,
                    value: dataCache[key]
                });
                delete dirty[key];
            });

            syncRequest('commit');
            lastError = 0;
            return 'true';
        },

        /**
         * LMSGetLastError - Get the last error code
         */
        LMSGetLastError: function() {
            return String(lastError);
        },

        /**
         * LMSGetErrorString - Get error description
         */
        LMSGetErrorString: function(errorCode) {
            errorCode = parseInt(errorCode, 10);
            return ERROR_CODES[errorCode] || 'Unknown error';
        },

        /**
         * LMSGetDiagnostic - Get diagnostic info
         */
        LMSGetDiagnostic: function(param) {
            return 'KeplerLMS SCORM 1.2 Shim - Error ' + lastError;
        }
    };

    // Expose API globally (SCORM 1.2 standard location)
    window.API = API;

    // Also expose on window.parent for iframed content
    if (window.parent && window.parent !== window) {
        try {
            window.parent.API = API;
        } catch (e) {
            // Cross-origin, can't set
        }
    }

    // Auto-initialize if config says so
    if (config.autoInit) {
        API.LMSInitialize('');
    }

    // Handle page unload - try to finish gracefully
    window.addEventListener('beforeunload', function() {
        if (initialized && !finished) {
            API.LMSCommit('');
        }
    });

    log('SCORM 1.2 API Shim loaded', { apiUrl: apiUrl, enrollmentId: enrollmentId });
})();
