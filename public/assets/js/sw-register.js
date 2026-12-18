if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        const path = window.location.pathname;
        const base = path.includes('/app') ? path.slice(0, path.indexOf('/app')) : path.replace(/\/$/, '');
        navigator.serviceWorker.register(`${base}/sw.js`).then((reg) => {
            reg.update().catch(() => {});
        }).catch(() => {});
    });
}
