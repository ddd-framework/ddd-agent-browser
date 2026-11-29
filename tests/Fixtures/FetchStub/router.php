<?php

declare(strict_types=1);

// a stub of the renderer's POST /browser/fetch for the fetchToFile test (php -S): `big` streams 64 MB in 1 MB chunks
// from the asked offset, `missing` answers the JSON outcome of a 404, `short` announces more bytes than it sends
$requestBody = json_decode((string)file_get_contents('php://input'));
$url = (string)($requestBody->url ?? '');
$offset = (int)($requestBody->offset ?? 0);
if (str_ends_with($url, '/missing')) {
    header('Content-Type: application/json');
    echo json_encode(['data' => ['reason' => 'HTTP_ERROR', 'statusCode' => 404, 'finalUrl' => $url]]);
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
