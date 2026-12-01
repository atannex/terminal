<?php

// A stand-in for a Pusher-protocol server's HTTP API (what the session
// worker calls), for WebSocketTransportTest: it writes each request it gets
// to PUSHER_LOG as a line of JSON and answers like the real one.

$log = getenv('PUSHER_LOG');

file_put_contents($log, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'query' => $_GET,
    'body' => file_get_contents('php://input'),
])."\n", FILE_APPEND | LOCK_EX);

header('Content-Type: application/json');
echo '{}';
