# zanhtml2pdf

`zanhtml2pdf` renders a complete HTML document into raw PDF bytes using a local headless Chromium instance over the Chrome DevTools Protocol (`http://127.0.0.1:9222/json/version`). Use it in PHP services that generate invoices, reports, or printable documents with full CSS and web-font rendering without shelling out to a command-line browser on every request. It discovers Chromium's WebSocket debugger URL over HTTP, opens a target tab, loads your document as a base64 `data:` URI so stylesheets, images, and fonts finish loading before printing, captures the PDF, and closes the tab.

It also provides `ZanHtml2Pdf::pageCount()` to count pages directly from uncompressed Skia PDF page-tree bytes.

## Installation

```sh
composer require zanhosting/zanhtml2pdf
```

Requires PHP 8.5 or newer with the extensions `ctype`, `curl`, `filter`, `hash`, `json`, `mbstring`, and `sodium`, plus a local Chromium-based browser exposing its DevTools HTTP endpoint on `http://127.0.0.1:9222` (that address is fixed). For example, start Chrome with `google-chrome --headless=new --remote-debugging-port=9222 --user-data-dir=/some/empty/folder`, and keep port 9222 bound to the loopback interface because anyone who can reach it controls the browser.

## Usage

```php
use ZanHosting\ZanHtml2Pdf\ZanHtml2Pdf;

$renderer = new ZanHtml2Pdf(); // takes an optional ZanCurl, for HTTP calls to the browser
$response = $renderer->render(html: '<!doctype html><html><body><h1>Hello</h1></body></html>');

if ($response->isError()) {
    throw new RuntimeException($response->errorMessage);
}

$pages = ZanHtml2Pdf::pageCount(pdfBytes: $response->pdfBytes);
file_put_contents('out.pdf', $response->pdfBytes);
```

`render()` returns a `ZanHtml2PdfResponse` containing `pdfBytes` on success, or `errorMessage` (with `isError()` returning `true`) on failure. It returns an error response instead of throwing if Chromium isn't running, the connection fails, the deadline expires, or the browser tab can't be closed afterward.

## Time limit

Each render uses a single deadline covering connecting, loading, and printing together:

- When PHP has a `max_execution_time` limit (30 seconds by default), the deadline is two-thirds of that limit (20 seconds with the default) and never more than 30 seconds.
- When `max_execution_time` is 0 (no limit), the deadline is 30 seconds.
- The deadline is also capped at the remaining request time minus 2 seconds, leaving room to close the browser tab and return a response before PHP aborts the request. If less time than that remains, `render()` returns an error immediately ("Too little of the request's time is left to render a PDF.").
- Because PHP doesn't expose when `set_time_limit()` last reset the timer, a request that has already run past its original limit receives the full two-thirds budget rather than a negative remainder.

If a render misses its deadline, `render()` returns an error response ("The PDF was not rendered within N seconds.") rather than throwing. A shutdown function registered once per script ensures the browser tab is always closed when a render ends, even if PHP terminates the request.

## Main components

- `ZanHtml2Pdf`: Connects to Chromium DevTools, renders HTML to PDF bytes (`render()`), and counts pages in Skia PDF output (`pageCount()`).
- `ZanHtml2PdfResponse`: Value object carrying either `pdfBytes` or an `errorMessage`.

## Security, contributing, and license

- **Security:** To report a vulnerability privately, follow the instructions in [SECURITY.md](SECURITY.md).
- **Contributing:** See [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.
- **License:** Licensed under the [Apache License 2.0](LICENSE).
