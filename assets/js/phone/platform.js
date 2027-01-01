// Which instructions a device needs. An iPad calls itself a Mac, but no Mac can be touched.
function platformOf(userAgent, touchPoints) {
    if (/iPhone|iPad|iPod/.test(userAgent) || (/Macintosh/.test(userAgent) && touchPoints > 1)) {
        return 'iphone';
    }

    return /Android/.test(userAgent) ? 'android' : null;
}

module.exports = { platformOf };
