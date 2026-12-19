// Opens the print dialog for the browser-printed sales bill. External file
// because the CSP (script-src 'self') blocks inline scripts.
window.addEventListener('load', () => {
    document.fonts.ready.then(() => window.print());
});
