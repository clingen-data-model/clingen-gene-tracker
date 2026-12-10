// Keep shared setup to browser APIs jsdom needs help with; test-specific
// globals stay local to each spec.

// Node 25+ ships its own global Web Storage, which shadows jsdom's and is
// undefined without --localstorage-file.
for (const key of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(globalThis, key, {
        configurable: true,
        value: jsdom.window[key],
    })
}
