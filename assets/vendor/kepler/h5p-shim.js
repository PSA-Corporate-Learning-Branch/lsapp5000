/**
 * KeplerLMS H5P xAPI Shim
 *
 * Listens for xAPI events from H5P content and records completion in KeplerLMS.
 * Much simpler than SCORM because H5P natively emits xAPI statements.
 *
 * Usage:
 *   Set window.KEPLER_H5P_CONFIG before including this script:
 *
 *   <script>
 *   window.KEPLER_H5P_CONFIG = {
 *       completeUrl: '/keplerlms/complete.php',
 *       enrollmentId: 123
 *   };
 *   </script>
 *   <script src="/keplerlms/assets/h5p-shim.js"></script>
 *
 * H5P content will emit xAPI events. This shim captures 'completed' and 'answered'
 * verbs and triggers KeplerLMS completion when appropriate conditions are met.
 */

(function() {
    'use strict';

    // Configuration
    var config = window.KEPLER_H5P_CONFIG || {};
    var completeUrl = config.completeUrl || '/keplerlms/complete.php';
    var enrollmentId = config.enrollmentId || 0;
    var debug = config.debug || false;
    var requirePassing = config.requirePassing !== false; // Default true: require passing score for scored content
    var passingScore = config.passingScore || 0.7; // 70% default passing threshold

    // State
    var completed = false;
    var statements = [];

    // Logging helper
    function log(msg, data) {
        if (debug) {
            console.log('[KeplerH5P] ' + msg, data !== undefined ? data : '');
        }
    }

    /**
     * Check if an xAPI statement indicates completion
     */
    function isCompletionStatement(statement) {
        if (!statement || !statement.verb || !statement.verb.id) {
            return false;
        }

        var verbId = statement.verb.id;

        // Common xAPI completion verbs
        var completionVerbs = [
            'http://adlnet.gov/expapi/verbs/completed',
            'http://adlnet.gov/expapi/verbs/passed',
            'http://adlnet.gov/expapi/verbs/mastered'
        ];

        return completionVerbs.indexOf(verbId) !== -1;
    }

    /**
     * Check if statement indicates failure (for gated content)
     */
    function isFailedStatement(statement) {
        if (!statement || !statement.verb || !statement.verb.id) {
            return false;
        }
        return statement.verb.id === 'http://adlnet.gov/expapi/verbs/failed';
    }

    /**
     * Extract score from xAPI statement result
     */
    function getScore(statement) {
        if (!statement || !statement.result) {
            return null;
        }

        var result = statement.result;

        // Check for scaled score (0-1)
        if (result.score && typeof result.score.scaled === 'number') {
            return {
                scaled: result.score.scaled,
                raw: result.score.raw,
                min: result.score.min,
                max: result.score.max
            };
        }

        // Calculate from raw/max
        if (result.score && typeof result.score.raw === 'number' && typeof result.score.max === 'number') {
            var scaled = result.score.max > 0 ? result.score.raw / result.score.max : 0;
            return {
                scaled: scaled,
                raw: result.score.raw,
                min: result.score.min || 0,
                max: result.score.max
            };
        }

        return null;
    }

    /**
     * Check if score meets passing threshold
     */
    function isPassing(statement) {
        var score = getScore(statement);
        if (!score) {
            // No score = content-only (not quiz), consider it passing
            return true;
        }
        return score.scaled >= passingScore;
    }

    /**
     * Trigger completion in KeplerLMS
     */
    function triggerCompletion(statement) {
        if (completed) {
            log('Already completed, ignoring');
            return;
        }

        if (!enrollmentId) {
            log('No enrollment ID, cannot complete');
            return;
        }

        var score = getScore(statement);

        log('Triggering completion', {
            verb: statement.verb.display,
            score: score
        });

        // Build form data
        var formData = new FormData();
        formData.append('enrollment_id', enrollmentId);
        formData.append('completion_method', 'h5p');
        formData.append('ajax', '1');

        if (score) {
            formData.append('score_raw', score.raw);
            formData.append('score_max', score.max);
            formData.append('score_scaled', score.scaled);
        }

        // Send completion request
        fetch(completeUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        })
        .then(function(response) {
            return response.json();
        })
        .then(function(data) {
            if (data.success) {
                completed = true;
                log('Completion recorded successfully');
                updateCompletionUI();
            } else {
                log('Completion failed', data.error);
            }
        })
        .catch(function(error) {
            log('Completion request error', error);
        });
    }

    /**
     * Update the completion form UI after successful completion
     */
    function updateCompletionUI() {
        var formEl = document.getElementById('kepler-completion-form');
        if (formEl) {
            formEl.innerHTML = '<div style="background:#d4edda;border:1px solid #c3e6cb;border-radius:8px;padding:20px;text-align:center;">' +
                '<p style="margin:0;color:#155724;font-size:1.1em;">' +
                '<strong>Course Completed</strong><br>Your completion has been recorded.</p></div>';
        }

        // Dispatch custom event for any page-level handlers
        var event = new CustomEvent('kepler:h5p:completed', {
            detail: { enrollmentId: enrollmentId }
        });
        document.dispatchEvent(event);
    }

    /**
     * Handle an xAPI statement
     */
    function handleStatement(statement) {
        statements.push(statement);

        var verbDisplay = statement.verb.display ?
            (statement.verb.display.en || statement.verb.display['en-US'] || JSON.stringify(statement.verb.display)) :
            statement.verb.id;

        log('xAPI statement received', {
            verb: verbDisplay,
            result: statement.result
        });

        // Check for completion
        if (isCompletionStatement(statement)) {
            // For scored content, check if passing is required
            if (requirePassing && !isPassing(statement)) {
                log('Completion statement received but score below passing threshold', {
                    required: passingScore,
                    actual: getScore(statement)
                });
                return;
            }

            triggerCompletion(statement);
        }
    }

    /**
     * Handle xAPI event from H5P.externalDispatcher (same-origin)
     */
    function handleH5PEvent(event) {
        if (event && event.data && event.data.statement) {
            handleStatement(event.data.statement);
        }
    }

    /**
     * Handle postMessage from H5P iframe (cross-origin or when H5P sends via postMessage)
     */
    function handlePostMessage(event) {
        // Validate message structure
        if (!event.data || event.data.type !== 'kepler-h5p-xapi') {
            return;
        }

        // Optionally validate origin if configured
        if (config.allowedOrigins && config.allowedOrigins.length > 0) {
            if (config.allowedOrigins.indexOf(event.origin) === -1) {
                log('Ignoring postMessage from untrusted origin', event.origin);
                return;
            }
        }

        if (event.data.statement) {
            handleStatement(event.data.statement);
        }
    }

    /**
     * Try to attach to H5P.externalDispatcher on an iframe
     */
    function attachToIframe(iframe) {
        try {
            var iframeWindow = iframe.contentWindow;
            if (iframeWindow && iframeWindow.H5P && iframeWindow.H5P.externalDispatcher) {
                iframeWindow.H5P.externalDispatcher.on('xAPI', handleH5PEvent);
                log('Attached to H5P.externalDispatcher in iframe');
                return true;
            }
        } catch (e) {
            // Cross-origin - cannot access iframe content
            log('Cannot access iframe (cross-origin), using postMessage fallback');
        }
        return false;
    }

    /**
     * Initialize: set up all event listeners
     */
    function init() {
        log('Initializing H5P xAPI shim', {
            enrollmentId: enrollmentId,
            completeUrl: completeUrl
        });

        // 1. Listen for postMessage (works for cross-origin iframes)
        window.addEventListener('message', handlePostMessage, false);

        // 2. Listen on H5P.externalDispatcher if H5P is on this page
        if (window.H5P && window.H5P.externalDispatcher) {
            window.H5P.externalDispatcher.on('xAPI', handleH5PEvent);
            log('Attached to H5P.externalDispatcher on parent page');
        }

        // 3. Watch for H5P iframes loading and try to attach directly
        var observer = new MutationObserver(function(mutations) {
            mutations.forEach(function(mutation) {
                mutation.addedNodes.forEach(function(node) {
                    if (node.tagName === 'IFRAME') {
                        node.addEventListener('load', function() {
                            attachToIframe(node);
                        });
                    }
                });
            });
        });

        observer.observe(document.body, { childList: true, subtree: true });

        // 4. Try to attach to any existing iframes
        var iframes = document.querySelectorAll('iframe');
        iframes.forEach(function(iframe) {
            // Try immediately (might already be loaded)
            attachToIframe(iframe);
            // And on load
            iframe.addEventListener('load', function() {
                attachToIframe(iframe);
            });
        });

        log('H5P xAPI shim ready');
    }

    // Expose API for manual operations
    window.KeplerH5P = {
        /**
         * Manually trigger completion (for custom completion logic)
         */
        complete: function() {
            triggerCompletion({
                verb: { id: 'http://adlnet.gov/expapi/verbs/completed', display: { en: 'completed' } },
                result: {}
            });
        },

        /**
         * Get all captured xAPI statements
         */
        getStatements: function() {
            return statements.slice();
        },

        /**
         * Check if already completed
         */
        isCompleted: function() {
            return completed;
        },

        /**
         * Manually handle a statement (for testing or custom integrations)
         */
        handleStatement: handleStatement
    };

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
