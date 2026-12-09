<?php

declare(strict_types=1);

// a stub of the renderer's POST /browser/fetch for the fetchToFile test (php -S): `big` streams 64 MB in 1 MB chunks
// from the asked offset (like a renderer before 0.10.4: it ignores `maxBytes`), `missing` answers the JSON outcome of a
// 404, `short` announces more bytes than it sends, `announced` the JSON TOO_LARGE of a file announced over the cap,
// `unsized` a file without a size the renderer cuts at the cap, `proxied` the same cut as a proxy that ends the answer
// cleanly, `exact` a file of exactly the cap with its size, `unreachable` a FETCH_FAILED with its cause; the last
// request body is written next to the router (`last-request.json`)
$requestBody = json_decode((string)file_get_contents('php://input'));
file_put_contents(sys_get_temp_dir() . '/browser-fetch-stub-last-request.json', json_encode($requestBody));
$url = (string)($requestBody->url ?? '');
$offset = (int)($requestBody->offset ?? 0);
$maxBytes = (int)($requestBody->maxBytes ?? 0);
if (str_ends_with($url, '/missing')) {
    header('Content-Type: application/json');
    echo json_encode(['data' => ['reason' => 'HTTP_ERROR', 'statusCode' => 404, 'finalUrl' => $url]]);
    return;
}
if (str_ends_with($url, '/announced')) {
    header('Content-Type: application/json');
    echo json_encode(['data' => ['reason' => 'TOO_LARGE', 'statusCode' => 200, 'finalUrl' => $url, 'maxBytes' => $maxBytes, 'totalSize' => 104857600, 'message' => 'the file is larger than the cap per download']]);
    return;
}
if (str_ends_with($url, '/unreachable')) {
    header('Content-Type: application/json');
    echo json_encode(['data' => ['reason' => 'FETCH_FAILED', 'statusCode' => null, 'finalUrl' => $url,
        'cause' => ['phase' => 'connect', 'code' => 'ENETUNREACH', 'family' => 'IPv6', 'address' => '2001:db8::1', 'tried' => 2]]]);
    return;
}
if (str_ends_with($url, '/unsized')) {
    // the renderer's cut at the cap: the bytes up to it, then the connection ends before the answer is complete
    header('Content-Type: application/octet-stream');
    header('X-Fetch-Reason: OK');
    header('X-Fetch-Status: 200');
    header('X-Fetch-Max-Bytes: ' . $maxBytes);
    header('X-Fetch-Final-Url: ' . rawurlencode($url));
    header('Content-Length: ' . ($maxBytes - $offset + 1));
    echo str_repeat('u', $maxBytes - $offset);
    flush();
    return;
}
if (str_ends_with($url, '/proxied') || str_ends_with($url, '/exact')) {
    // `proxied`: the bytes up to the cap in a complete answer without a size; `exact`: the same with its size
    header('Content-Type: application/octet-stream');
    header('X-Fetch-Reason: OK');
    header('X-Fetch-Status: 200');
    header('X-Fetch-Max-Bytes: ' . $maxBytes);
    header('X-Fetch-Final-Url: ' . rawurlencode($url));
    if (str_ends_with($url, '/exact')) {
        header('X-Fetch-Total-Size: ' . $maxBytes);
    }
    echo str_repeat('p', $maxBytes - $offset);
    return;
}
$totalSize = str_ends_with($url, '/short') ? 2 * 1048576 : 64 * 1048576;
$sentSize = str_ends_with($url, '/short') ? 1048576 : $totalSize;
header('Content-Type: application/octet-stream');
header('X-Fetch-Reason: OK');
header('X-Fetch-Status: ' . ($offset > 0 ? 206 : 200));
header('X-Fetch-Content-Type: application/zip');
header('X-Fetch-Total-Size: ' . $totalSize);
header('X-Fetch-Final-Url: ' . rawurlencode($url));
$chunk = str_repeat('a', 1048576);
for ($position = $offset; $position < $sentSize; $position += strlen($chunk)) {
    echo substr($chunk, 0, min(strlen($chunk), $sentSize - $position));
    flush();
}
