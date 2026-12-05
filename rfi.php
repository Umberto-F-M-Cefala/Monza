<?php

declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function rispondiErroreJson(int $statusCode, string $messaggio, array $extra = []): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array_merge([
        'success' => false,
        'error' => $messaggio,
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    rispondiErroreJson(405, 'Metodo non consentito');
}

$hostConsentitiExtra = [];
$hostCorrente = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$hostCorrenteSenzaPorta = preg_replace('/:\d+$/', '', $hostCorrente) ?? '';

$hostAutorizzati = array_values(array_filter(array_unique(array_merge(
    [$hostCorrente, $hostCorrenteSenzaPorta],
    array_map('strtolower', $hostConsentitiExtra)
))));

$origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
$referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));

$estraiHost = static function (string $url): string {
    if ($url === '') {
        return '';
    }
    $parti = parse_url($url);
    if (!is_array($parti) || empty($parti['host'])) {
        return '';
    }
    $host = strtolower((string) $parti['host']);
    if (!empty($parti['port'])) {
        return $host . ':' . (int) $parti['port'];
    }
    return $host;
};

if ($origin !== '') {
    $hostOrigin = $estraiHost($origin);
    $hostOriginBase = preg_replace('/:\d+$/', '', $hostOrigin) ?? '';
    if (
        $hostOrigin === '' ||
        (!in_array($hostOrigin, $hostAutorizzati, true) && !in_array($hostOriginBase, $hostAutorizzati, true))
    ) {
        rispondiErroreJson(403, 'Origine della richiesta non autorizzata');
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
} elseif ($referer !== '') {
    $hostReferer = $estraiHost($referer);
    $hostRefererBase = preg_replace('/:\d+$/', '', $hostReferer) ?? '';
    if (
        $hostReferer === '' ||
        (!in_array($hostReferer, $hostAutorizzati, true) && !in_array($hostRefererBase, $hostAutorizzati, true))
    ) {
        rispondiErroreJson(403, 'Referer della richiesta non autorizzato');
    }
    header('Vary: Referer');
}

$url = 'https://iechub.rfi.it/ArriviPartenze/arrivalsdepartures/Monitor?placeId=1841&arrivals=False';
$maxBytes = 3 * 1024 * 1024;
$contentTypeRicevuto = '';
$byteSuperati = false;
$buffer = '';

$cookieFile = tempnam(sys_get_temp_dir(), 'rfi_cookie_');

$ch = curl_init($url);
if ($ch === false) {
    if ($cookieFile && file_exists($cookieFile)) {
        @unlink($cookieFile);
    }
    rispondiErroreJson(500, 'Impossibile inizializzare cURL');
}

$curlOpts = [
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 5,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_ENCODING => '',
    CURLOPT_REFERER => 'https://iechub.rfi.it/ArriviPartenze/arrivalsdepartures/Monitor',
    CURLOPT_HTTPHEADER => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: it-IT,it;q=0.9,en-US;q=0.8,en;q=0.7',
        'Upgrade-Insecure-Requests: 1',
    ],
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    CURLOPT_HEADERFUNCTION => static function ($curlHandle, string $headerLine) use (&$contentTypeRicevuto): int {
        $len = strlen($headerLine);
        if (stripos($headerLine, 'Content-Type:') === 0) {
            $valore = trim(substr($headerLine, strlen('Content-Type:')));
            $contentTypeRicevuto = strtolower($valore);
        }
        return $len;
    },
    CURLOPT_WRITEFUNCTION => static function ($curlHandle, string $chunk) use ($maxBytes, &$byteSuperati, &$buffer): int {
        $chunkLen = strlen($chunk);
        if (strlen($buffer) + $chunkLen > $maxBytes) {
            $byteSuperati = true;
            return 0;
        }
        $buffer .= $chunk;
        return $chunkLen;
    },
];

if ($cookieFile) {
    $curlOpts[CURLOPT_COOKIEJAR] = $cookieFile;
    $curlOpts[CURLOPT_COOKIEFILE] = $cookieFile;
}

curl_setopt_array($ch, $curlOpts);

$eseguito = curl_exec($ch);
$curlErrno = curl_errno($ch);
$curlError = curl_error($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

if ($cookieFile && file_exists($cookieFile)) {
    @unlink($cookieFile);
}

if ($byteSuperati) {
    rispondiErroreJson(502, 'Risposta RFI troppo grande (superato limite di 3 MB)');
}

if ($eseguito === false || $curlErrno !== 0) {
    $codiceHttp = in_array($curlErrno, [CURLE_OPERATION_TIMEDOUT, CURLE_COULDNT_CONNECT], true) ? 504 : 502;
    rispondiErroreJson($codiceHttp, 'Errore di rete durante il contatto con RFI', [
        'curl_errno' => $curlErrno,
        'curl_error' => $curlError !== '' ? $curlError : 'Errore cURL non specificato',
    ]);
}

if ($status !== 200) {
    rispondiErroreJson(502, 'Servizio RFI temporaneamente non disponibile', [
        'http_status' => $status,
        'effective_url' => $effectiveUrl,
    ]);
}

if (
    $contentTypeRicevuto !== '' &&
    stripos($contentTypeRicevuto, 'text/html') === false &&
    stripos($contentTypeRicevuto, 'application/xhtml+xml') === false
) {
    rispondiErroreJson(502, 'Risposta RFI non HTML bloccata', [
        'content_type' => $contentTypeRicevuto,
    ]);
}

if ($buffer === '') {
    rispondiErroreJson(502, 'Contenuto HTML RFI vuoto');
}

header('Content-Type: text/html; charset=UTF-8');
header('X-RFI-Bytes: ' . strlen($buffer));
header('X-RFI-Has-BodyTab: ' . (stripos($buffer, 'bodyTabId') !== false ? '1' : '0'));
echo $buffer;
