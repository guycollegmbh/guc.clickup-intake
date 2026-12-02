// Loaded before Office.js: collects early errors and CSP violations for the sidebar's error
// message (resources/js/outlook-addin/taskpane.js). Plain script, no build step.
(function () {
    var problems = (window.__intakeProblems = []);

    function note(text) {
        if (text && problems.length < 5 && problems.indexOf(text) === -1) {
            problems.push(String(text).slice(0, 300));
        }
    }

    window.__intakeNote = note;

    window.addEventListener('error', function (event) {
        var error = event.error || {};
        var where = event.filename ? ' (' + event.filename.split('?')[0] + ':' + event.lineno + ')' : '';
        note('Fehler: ' + (error.name ? error.name + ': ' : '') + (error.message || event.message) + where);
    });

    window.addEventListener('unhandledrejection', function (event) {
        var reason = event.reason || {};
        note('Fehler: ' + (reason.errorCode || reason.name || '') + ' ' + (reason.message || String(event.reason)));
    });

    document.addEventListener('securitypolicyviolation', function (event) {
        note('CSP blockiert ' + event.effectiveDirective + ': ' + (event.blockedURI || 'inline/eval'));
    });
})();
