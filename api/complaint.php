<?php
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$allowedHosts = ['www.savagecabbagez.com', 'savagecabbagez.com'];
$host = $_SERVER['HTTP_HOST'] ?? '';
if (in_array($host, $allowedHosts, true) && (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on')) {
    header('Location: https://' . $host . parse_url($_SERVER['REQUEST_URI'] ?? '/complaints.html', PHP_URL_PATH), true, 302);
    exit;
}

function cleanText(string $value, int $limit): string
{
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '');
    if (function_exists('mb_substr')) return mb_substr($value, 0, $limit);
    return substr($value, 0, $limit);
}

function redirectWith(string $query): void
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.\-\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    header('Location: ' . $scheme . '://' . $host . '/complaints.html?' . $query, true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirectWith('error=invalid');
}

$honeypot = cleanText((string) ($_POST['website'] ?? ''), 100);
if ($honeypot !== '') {
    redirectWith('error=spam');
}

$sessionKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
$rateDir = dirname(__DIR__) . '/cache';
$rateFile = $rateDir . '/complaint-rate-' . substr($sessionKey, 0, 24) . '.json';
if (!is_dir($rateDir)) {
    @mkdir($rateDir, 0755, true);
}
$attempts = [];
if (is_file($rateFile)) {
    $decoded = json_decode((string) @file_get_contents($rateFile), true);
    if (is_array($decoded)) $attempts = $decoded;
}
$now = time();
$attempts = array_values(array_filter($attempts, static fn($timestamp) => is_int($timestamp) && $timestamp > $now - 3600));
if (count($attempts) >= 5) {
    redirectWith('error=rate');
}

$name = cleanText((string) ($_POST['name'] ?? ''), 120);
$email = cleanText((string) ($_POST['email'] ?? ''), 254);
$platform = cleanText((string) ($_POST['platform'] ?? ''), 40);
$tournament = cleanText((string) ($_POST['tournament'] ?? ''), 200);
$complaintType = cleanText((string) ($_POST['complaint_type'] ?? ''), 80);
$details = cleanText((string) ($_POST['details'] ?? ''), 5000);
$screenshot = cleanText((string) ($_POST['screenshot'] ?? ''), 500);
$accepted = ($_POST['accept'] ?? '') === 'on';

$platforms = ['TikTok', 'Twitch', 'Kick', 'YouTube', 'Discord', 'Other'];
$types = ['Result or scoring', 'Prize or payment', 'Player behaviour or cheating', 'Moderator or host', 'Privacy or my information', 'Other'];

$errors = [];
if ($name === '') $errors[] = 'name';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'email';
if (!in_array($platform, $platforms, true)) $errors[] = 'platform';
if ($tournament === '') $errors[] = 'tournament';
if (!in_array($complaintType, $types, true)) $errors[] = 'complaint_type';
if ($details === '' || (function_exists('mb_strlen') ? mb_strlen($details) : strlen($details)) < 20) $errors[] = 'details';
if ($screenshot !== '' && !filter_var($screenshot, FILTER_VALIDATE_URL)) $errors[] = 'screenshot';
if (!$accepted) $errors[] = 'accept';

if ($errors) {
    redirectWith('error=validation');
}

$attempts[] = $now;
@file_put_contents($rateFile, json_encode($attempts));

$from = 'no-reply@savagecabbagez.com';
$replyTo = str_replace(["\r", "\n"], '', $email);
$staffSubject = 'Savage Squad complaint: ' . $tournament;
$staffBody = "Name/username: {$name}\nEmail: {$email}\nPlatform: {$platform}\nTournament/name/date: {$tournament}\nComplaint type: {$complaintType}\n\nWhat happened:\n{$details}\n\nScreenshot/clip:\n" . ($screenshot ?: 'Not provided') . "\n";
$headers = [
    'From: SavageCabbagez <' . $from . '>',
    'Reply-To: ' . $replyTo,
    'Return-Path: <' . $from . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: PHP/' . phpversion(),
];
$headerString = implode("\r\n", $headers);

$staffSent = mail(
    'complaints@savagecabbagez.com',
    $staffSubject,
    $staffBody,
    $headerString,
    '-f' . $from
);

$confirmSubject = 'We received your Savage Squad complaint';
$confirmBody = "Hi {$name},\n\nThanks - we received your complaint and will reply within 14 days. If the complaint is about tournament results, it must have been sent within 7 days of the tournament.\n\nSavageCabbagez";
$confirmHeaders = [
    'From: SavageCabbagez <' . $from . '>',
    'Return-Path: <' . $from . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: PHP/' . phpversion(),
];
$visitorSent = mail(
    $replyTo,
    $confirmSubject,
    $confirmBody,
    implode("\r\n", $confirmHeaders),
    '-f' . $from
);

if (!$staffSent) {
    redirectWith('error=send');
}
redirectWith('success=1');
