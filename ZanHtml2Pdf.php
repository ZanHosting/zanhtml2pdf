<?php

declare(strict_types=1);

namespace ZanHosting\ZanHtml2Pdf;

use ZanHosting\ZanCurl\ZanCurl;
use ZanHosting\ZanHtml2Pdf\_dto\DevTools;
use ZanHosting\ZanHtml2Pdf\_dto\ZanHtml2PdfResponse;
use ZanHosting\ZanUtils\ZanUtils;
use ZanHosting\ZanWebSocket\ZanWebSocket;
use function array_key_exists;
use function array_map;
use function base64_decode;
use function base64_encode;
use function ceil;
use function ini_get;
use function intval;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function min;
use function preg_match_all;
use function rawurlencode;
use function register_shutdown_function;
use function sprintf;
use function str_starts_with;
use const CURLOPT_PROTOCOLS;
use const CURLOPT_TIMEOUT;
use const CURLPROTO_HTTP;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

final class ZanHtml2Pdf
{
    private const string DEVTOOLS_URL = 'http://127.0.0.1:9222';
    /** The longest one render takes, whatever the request's own limit allows. */
    private const int MOST_RENDER_SECONDS = 30;
    /** What a render leaves of the request's time, to close its page and answer. */
    private const int SECONDS_KEPT_BACK = 2;
    private const int DEVTOOLS_HTTP_SECONDS = 2;
    private const int MAX_MESSAGE_BYTES = 100_000_000;

    /** The page a render has open, for closeAbandonedPage(). */
    private static ?string $openTargetId = null;
    private static bool $closesAtShutdown = false;

    private int $nextCommandId = 1;

    public function __construct(
        private ZanCurl $curl = new ZanCurl(),
    ) {}

    /**
     * How many pages a PDF this renders has. Chromium's PDF writer (Skia)
     * writes its page tree uncompressed, and each node of it names the
     * pages under it as `/Count`, so the root's, the largest, is the
     * whole document's. A PDF that names none counts as one page.
     */
    public static function pageCount(string $pdfBytes): int
    {
        preg_match_all(
            pattern: '~/Type\s*/Pages\b[^>]*?/Count\s+(\d+)~',
            subject: $pdfBytes,
            matches: $counts,
        );
        return max([1, ...array_map(callback: intval(...), array: $counts[1])]);
    }

    /**
     * Render a complete HTML document into a raw-PDF response.
     */
    public function render(string $html): ZanHtml2PdfResponse
    {
        $seconds = self::renderSeconds();
        if ($seconds <= 0) {
            return $this->errorResponse(
                errorMessage: 'Too little of the request\'s time is left to render a PDF.',
            );
        }
        $deadline = microtime(as_float: true) + $seconds;

        // A request PHP stops runs no `finally`, only its shutdown functions. A worker keeps one
        // registered until its script ends, so it is registered once.
        if (!self::$closesAtShutdown) {
            register_shutdown_function(callback: self::closeAbandonedPage(...));
            self::$closesAtShutdown = true;
        }

        $discovery = $this->discoverWebSocketUrl();
        if ($discovery->isError()) {
            return $this->errorResponse(errorMessage: $discovery->errorMessage);
        }

        $webSocketUrl = $discovery->data['webSocketUrl'];
        $webSocket = new ZanWebSocket();
        $connection = $webSocket->connect(
            url: $webSocketUrl,
            timeoutSeconds: (int)ceil(num: $seconds),
            maxMessageBytes: self::MAX_MESSAGE_BYTES,
        );
        if ($connection->isError()) {
            return $this->errorResponse(
                errorMessage: 'Chromium DevTools connection failed: '
                    . $connection->errorMessage,
            );
        }

        $webSocket->setDeadline(deadline: $deadline);

        $this->nextCommandId = 1;
        $cleanupError = '';
        try {
            $render = $this->renderDocument(
                webSocket: $webSocket,
                html: $html,
            );
        } finally {
            // Closed over HTTP, because a read that timed out may have left the WebSocket part way through a message.
            if (self::$openTargetId !== null) {
                $cleanupError = self::closePage(curl: $this->curl, targetId: self::$openTargetId);
                self::$openTargetId = null;
            }
            $webSocket->close();
        }

        if ($render->isError() && microtime(as_float: true) >= $deadline) {
            return $this->errorResponse(
                errorMessage: sprintf('The PDF was not rendered within %.0f seconds.', $seconds),
            );
        }
        if ($render->isError()) {
            return $this->errorResponse(errorMessage: $render->errorMessage);
        }
        if ($cleanupError !== '') {
            return $this->errorResponse(errorMessage: $cleanupError);
        }

        return new ZanHtml2PdfResponse(
            pdfBytes: $render->data['pdfBytes'],
        );
    }

    /**
     * How long a render may take: two thirds of PHP's time limit, and no
     * more than the request has left, so it ends in an answer and not in
     * PHP stopping the request.
     */
    private static function renderSeconds(): float
    {
        $limit = (int)ini_get(option: 'max_execution_time');
        if ($limit <= 0) {
            return self::MOST_RENDER_SECONDS;
        }
        $seconds = min(self::MOST_RENDER_SECONDS, ($limit * 2) / 3);
        $startedAt = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (!is_float(value: $startedAt)) {
            return $seconds;
        }
        // PHP counts the limit from the request's start, or from the last set_time_limit(), which
        // it does not tell. A request still running past start + limit was given a new one.
        $secondsLeft = $startedAt + $limit - microtime(as_float: true);
        return $secondsLeft > 0
            ? min($seconds, $secondsLeft - self::SECONDS_KEPT_BACK)
            : $seconds;
    }

    /** Close the page of a render the request ended in the middle of. */
    private static function closeAbandonedPage(): void
    {
        if (self::$openTargetId !== null) {
            self::closePage(curl: new ZanCurl(), targetId: self::$openTargetId);
            self::$openTargetId = null;
        }
    }

    /** @return string What went wrong, or '' once Chromium has taken the close. */
    private static function closePage(ZanCurl $curl, string $targetId): string
    {
        $response = $curl->sendRequest(
            url: self::DEVTOOLS_URL . '/json/close/' . rawurlencode(string: $targetId),
            customOptions: self::devToolsHttpOptions(),
            // The local Chromium on a fixed loopback address, never a public one.
            publicDestinationOnly: false,
        );
        if ($response->isError()) {
            return 'Chromium page was not closed: ' . $response->errorMessage;
        }
        return $response->httpStatusCode === 200
            ? ''
            : "Chromium page was not closed: HTTP {$response->httpStatusCode}.";
    }

    /** @return array<int, int> */
    private static function devToolsHttpOptions(): array
    {
        return [
            // Chromium exposes DevTools over HTTP on loopback.
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_TIMEOUT => self::DEVTOOLS_HTTP_SECONDS,
        ];
    }

    private function discoverWebSocketUrl(): DevTools
    {
        $response = $this->curl->sendRequest(
            url: self::DEVTOOLS_URL . '/json/version',
            customOptions: self::devToolsHttpOptions(),
            // The local Chromium on a fixed loopback address, never a public one.
            publicDestinationOnly: false,
        );
        if ($response->isError()) {
            return new DevTools(
                errorMessage: 'Chromium DevTools discovery failed: '
                    . $response->errorMessage,
            );
        }
        if ($response->httpStatusCode !== 200) {
            return new DevTools(
                errorMessage: 'Chromium DevTools discovery returned HTTP '
                    . $response->httpStatusCode
                    . '.',
            );
        }

        $document = ZanUtils::decodeJsonArray(json: $response->body);
        if ($document === null) {
            return new DevTools(
                errorMessage: 'Chromium DevTools discovery returned invalid JSON.',
            );
        }

        $webSocketUrl = $document['webSocketDebuggerUrl'] ?? null;
        if (!is_string(value: $webSocketUrl) || $webSocketUrl === '') {
            return new DevTools(
                errorMessage: 'Chromium DevTools discovery omitted the WebSocket URL.',
            );
        }

        return new DevTools(
            data: ['webSocketUrl' => $webSocketUrl],
        );
    }

    private function renderDocument(
        ZanWebSocket $webSocket,
        string $html,
    ): DevTools {
        $target = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Target.createTarget',
            parameters: ['url' => 'about:blank'],
        );
        if ($target->isError()) {
            return $target;
        }
        $targetIdValue = $target->data['targetId'] ?? null;
        if (!is_string(value: $targetIdValue) || $targetIdValue === '') {
            return new DevTools(
                errorMessage: 'Chromium returned an invalid target ID.',
            );
        }
        self::$openTargetId = $targetIdValue;

        $attach = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Target.attachToTarget',
            parameters: [
                'targetId' => $targetIdValue,
                'flatten' => true,
            ],
        );
        if ($attach->isError()) {
            return $attach;
        }
        $sessionId = $attach->data['sessionId'] ?? null;
        if (!is_string(value: $sessionId) || $sessionId === '') {
            return new DevTools(
                errorMessage: 'Chromium returned an invalid session ID.',
            );
        }

        $pageEnable = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Page.enable',
            sessionId: $sessionId,
        );
        if ($pageEnable->isError()) {
            return $pageEnable;
        }

        // A navigation, so the page's load waits for its stylesheets, their @imports, its
        // pictures and the faces its text is set in, as any page's does: a document set in
        // place reads complete before any of them arrives, and prints with fallbacks.
        $navigation = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Page.navigate',
            parameters: [
                'url' =>
                    'data:text/html;charset=utf-8;base64,'
                        . base64_encode(string: $html),
            ],
            sessionId: $sessionId,
        );
        if ($navigation->isError()) {
            return $navigation;
        }
        $refused = $navigation->data['errorText'] ?? null;
        if (is_string(value: $refused) && $refused !== '') {
            return new DevTools(
                errorMessage: "Chromium did not open the document: {$refused}",
            );
        }

        $documentReady = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Runtime.evaluate',
            parameters: [
                'expression' => <<<'JAVASCRIPT'
                    (async () => {
                        if (document.readyState !== 'complete') {
                            await new Promise(resolve => {
                                window.addEventListener('load', resolve, {once: true});
                            });
                        }
                        await document.fonts.ready;
                        return true;
                    })()
                    JAVASCRIPT,
                'awaitPromise' => true,
                'returnByValue' => true,
            ],
            sessionId: $sessionId,
        );
        if ($documentReady->isError()) {
            return $documentReady;
        }
        if (isset($documentReady->data['exceptionDetails'])) {
            return new DevTools(
                errorMessage: 'Chromium failed while waiting for the document to load.',
            );
        }

        $pdf = $this->sendCommand(
            webSocket: $webSocket,
            method: 'Page.printToPDF',
            parameters: [
                'displayHeaderFooter' => false,
                'printBackground' => true,
                'preferCSSPageSize' => true,
            ],
            sessionId: $sessionId,
        );
        if ($pdf->isError()) {
            return $pdf;
        }

        $encodedPdf = $pdf->data['data'] ?? null;
        if (!is_string(value: $encodedPdf) || $encodedPdf === '') {
            return new DevTools(
                errorMessage: 'Chromium returned empty PDF data.',
            );
        }
        $pdfBytes = base64_decode(string: $encodedPdf, strict: true);
        if (
            $pdfBytes === false
            || !str_starts_with(haystack: $pdfBytes, needle: '%PDF-')
        ) {
            return new DevTools(
                errorMessage: 'Chromium returned invalid PDF data.',
            );
        }

        return new DevTools(
            data: ['pdfBytes' => $pdfBytes],
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function sendCommand(
        ZanWebSocket $webSocket,
        string $method,
        array $parameters = [],
        ?string $sessionId = null,
    ): DevTools {
        $commandId = $this->nextCommandId++;
        $command = [
            'id' => $commandId,
            'method' => $method,
        ];
        if ($parameters !== []) {
            $command['params'] = $parameters;
        }
        if ($sessionId !== null) {
            $command['sessionId'] = $sessionId;
        }

        $send = $webSocket->sendText(
            payload: json_encode(
                value: $command,
                flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ),
        );
        if ($send->isError()) {
            return new DevTools(
                errorMessage: 'Chromium DevTools write failed: '
                    . $send->errorMessage,
            );
        }

        while (true) {
            $received = $this->receiveMessage(webSocket: $webSocket);
            if ($received->isError()) {
                return $received;
            }
            if (!array_key_exists(key: 'id', array: $received->data)) {
                continue;
            }

            $responseId = $received->data['id'];
            if (!is_int(value: $responseId) || $responseId !== $commandId) {
                return new DevTools(
                    errorMessage: 'Chromium returned an unexpected command response.',
                );
            }

            if (isset($received->data['error'])) {
                $error = $received->data['error'];
                $errorMessage = is_array(value: $error)
                && is_string(value: $error['message'] ?? null)
                    ? $error['message']
                    : 'Unknown DevTools error';
                return new DevTools(
                    errorMessage: sprintf(
                        'Chromium command %s failed: %s.',
                        $method,
                        $errorMessage,
                    ),
                );
            }

            $result = $received->data['result'] ?? null;
            if (!is_array(value: $result)) {
                return new DevTools(
                    errorMessage: "Chromium command {$method} returned invalid data.",
                );
            }
            return new DevTools(data: $result);
        }
    }

    private function receiveMessage(
        ZanWebSocket $webSocket,
    ): DevTools {
        $response = $webSocket->receiveText();
        if ($response->isError()) {
            return new DevTools(
                errorMessage: 'Chromium DevTools read failed: '
                    . $response->errorMessage,
            );
        }

        $message = ZanUtils::decodeJsonArray(json: $response->payload);
        if ($message === null) {
            return new DevTools(
                errorMessage: 'Chromium returned invalid DevTools JSON.',
            );
        }

        return new DevTools(data: $message);
    }

    private function errorResponse(string $errorMessage): ZanHtml2PdfResponse
    {
        return new ZanHtml2PdfResponse(errorMessage: $errorMessage);
    }
}
