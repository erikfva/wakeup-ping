
<?php

// ==== CONFIG ====
$EXPECTED_TOKEN = 'your-server-key';

// ==== HELPERS ====
function respond($code, $message, $extra = array()) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(array_merge(
        array('message' => $message),
        $extra
    ));
    exit;
}

// ==== ONLY ALLOW INCOMING POST ====
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, 'Method Not Allowed');
}

// ==== GET INCOMING HEADERS ====
// These headers belong to the request calling this PHP endpoint.
if (function_exists('getallheaders')) {
    $incomingHeaders = getallheaders();
} else {
    $incomingHeaders = array();

    foreach ($_SERVER as $name => $value) {
        if (substr($name, 0, 5) === 'HTTP_') {
            $key = str_replace(
                ' ',
                '-',
                ucwords(strtolower(
                    str_replace('_', ' ', substr($name, 5))
                ))
            );

            $incomingHeaders[$key] = $value;
        }
    }

    // Some environments expose Content-Type separately.
    if (isset($_SERVER['CONTENT_TYPE'])) {
        $incomingHeaders['Content-Type'] = $_SERVER['CONTENT_TYPE'];
    }
}

// ==== AUTHENTICATE INCOMING REQUEST ====
$token = null;

foreach ($incomingHeaders as $key => $value) {
    if (strtolower($key) === 'server-token') {
        $token = $value;
        break;
    }
}

if (!is_string($token) || $token === '' ||
    !hash_equals($EXPECTED_TOKEN, $token)) {
    respond(401, 'Unauthorized');
}

// ==== READ JSON BODY ====
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (json_last_error() !== JSON_ERROR_NONE ||
    !is_array($input) ||
    !isset($input['url'])) {
    respond(400, 'Invalid JSON. Expecting a body with "url"');
}

// ==== VALIDATE TARGET URL ====
$url = $input['url'];

if (!is_string($url) ||
    !filter_var($url, FILTER_VALIDATE_URL)) {
    respond(400, 'Invalid URL');
}

$scheme = strtolower(parse_url($url, PHP_URL_SCHEME));

if (!in_array($scheme, array('http', 'https'), true)) {
    respond(400, 'Only HTTP and HTTPS URLs are allowed');
}

// ==== OUTGOING HTTP METHOD ====
// This controls the request sent to the target, not this endpoint.
$method = isset($input['method'])
    ? strtoupper($input['method'])
    : 'GET';

if (!is_string($method) ||
    !in_array($method, array('GET', 'POST'), true)) {
    respond(400, 'Unsupported method. Use GET or POST');
}

// ==== OUTGOING PARAMETERS ====
$params = isset($input['params']) ? $input['params'] : array();

if (!is_array($params)) {
    respond(400, '"params" must be a JSON object or array');
}

// ==== OUTGOING HEADERS ====
// These headers belong ONLY to the target URL request.
// The incoming Server-Token is never forwarded.
$customHeaders = isset($input['headers'])
    ? $input['headers']
    : array();

if (!is_array($customHeaders)) {
    respond(400, '"headers" must be a JSON object');
}

// Default outgoing headers.
$outgoingHeaders = array(
    'Accept' => 'application/json'
);

foreach ($customHeaders as $name => $value) {
    if (!is_string($name) ||
        !is_string($value) ||
        !preg_match(
            '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/',
            $name
        ) ||
        preg_match('/[\r\n]/', $value)) {
        respond(400, 'Invalid outgoing header name or value');
    }

    $lowerName = strtolower($name);

    // Prevent callers from overriding HTTP transport headers.
    if (in_array($lowerName, array(
        'host',
        'content-length',
        'transfer-encoding',
        'connection'
    ), true)) {
        respond(400, 'Outgoing header not allowed: ' . $name);
    }

    // Replace an existing header case-insensitively.
    foreach (array_keys($outgoingHeaders) as $existingName) {
        if (strtolower($existingName) === $lowerName) {
            unset($outgoingHeaders[$existingName]);
        }
    }

    $outgoingHeaders[$name] = $value;
}

// ==== PREPARE TARGET URL AND BODY ====
$requestBody = null;

if ($method === 'GET') {
    // Append params to the URL query string.
    if (!empty($params)) {
        $parts = explode('#', $url, 2);
        $baseUrl = $parts[0];
        $fragment = isset($parts[1]) ? '#' . $parts[1] : '';

        $query = http_build_query($params);
        $separator = (strpos($baseUrl, '?') !== false)
            ? '&'
            : '?';

        $url = $baseUrl . $separator . $query . $fragment;
    }
} else {
    // POST sends params as a JSON body.
    $requestBody = json_encode($params);

    if ($requestBody === false) {
        respond(400, 'Could not encode params as JSON');
    }

    // Set Content-Type only if the caller did not supply one.
    $hasContentType = false;

    foreach ($outgoingHeaders as $name => $value) {
        if (strtolower($name) === 'content-type') {
            $hasContentType = true;
            break;
        }
    }

    if (!$hasContentType) {
        $outgoingHeaders['Content-Type'] = 'application/json';
    }
}

// ==== BUILD OUTGOING HEADER LINES ====
$headerLines = array();

foreach ($outgoingHeaders as $name => $value) {
    $headerLines[] = $name . ': ' . $value;
}

// ==== BUILD HTTP REQUEST ====
$options = array(
    'http' => array(
        'method' => $method,
        'timeout' => 10,
        'ignore_errors' => true,
        'follow_location' => 0,
        'header' => implode("\r\n", $headerLines)
    )
);

if ($method === 'POST') {
    $options['http']['content'] = $requestBody;
}

$context = stream_context_create($options);

// ==== CALL TARGET URL ====
$result = @file_get_contents($url, false, $context);

if ($result === false) {
    respond(502, 'Could not connect to target URL', array(
        'url' => $url,
        'method' => $method
    ));
}

// ==== READ TARGET HTTP STATUS ====
// $http_response_header is generated by PHP for this request.
$statusCode = 0;

if (isset($http_response_header) &&
    is_array($http_response_header)) {
    foreach ($http_response_header as $headerLine) {
        if (preg_match(
            '/^HTTP\/\S+\s+(\d{3})/',
            $headerLine,
            $matches
        )) {
            $statusCode = (int) $matches[1];
        }
    }
}

// ==== RETURN RESULT TO CALLER ====
respond(200, 'Wakeup request completed', array(
    'url' => $url,
    'method' => $method,
    'target_status_code' => $statusCode,
    'success' => (
        $statusCode >= 200 &&
        $statusCode < 300
    ),
    'response' => $result
));
