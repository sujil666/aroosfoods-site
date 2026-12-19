<?php
// Contact form handler for Hostinger. Emails the enquiry to the sales inbox.
// Validates every field, blocks header injection, and has simple spam and rate limits.

const TO_EMAIL   = 'sales@aroosfoods.com';
const FROM_EMAIL = 'sales@aroosfoods.com'; // must be an address on this domain for Hostinger to send
const MAX_PER_HOUR = 5;

ini_set('display_errors', '0'); // never show PHP warnings to visitors
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function reply(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['ok' => false, 'error' => 'Please use the contact form.']);
}

// Spam traps: hidden field must be empty, and the form must be open at least 3 seconds.
$loadedAt = (int) ($_POST['t'] ?? 0);
if (!empty($_POST['website']) || ($loadedAt > 0 && (microtime(true) * 1000 - $loadedAt) < 3000)) {
    reply(200, ['ok' => true]); // pretend success to bots
}

// Rate limit per visitor IP.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$file = sys_get_temp_dir() . '/aroos_contact_' . hash('sha256', $ip);
$now = time();
$hits = array_filter(
    is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [],
    fn($ts) => is_int($ts) && $ts > $now - 3600
);
if (count($hits) >= MAX_PER_HOUR) {
    reply(429, ['ok' => false, 'error' => 'You have sent several messages already. Please call or WhatsApp us instead.']);
}

function field(string $key, int $max): string {
    $v = trim((string) ($_POST[$key] ?? ''));
    $v = preg_replace('/[^\P{C}\n\t]/u', '', $v) ?? ''; // strip control characters except newline/tab
    return mb_substr($v, 0, $max);
}

$name    = str_replace(["\r", "\n"], ' ', field('name', 100));
$phone   = str_replace(["\r", "\n"], ' ', field('phone', 30));
$email   = str_replace(["\r", "\n"], '', field('email', 150));
$subject = str_replace(["\r", "\n"], ' ', field('subject', 80));
$message = field('message', 3000);

$allowedSubjects = [
    'Bulk / business supply quote', 'Tender chicken breast', 'Chicken mince',
    'Chicken drumsticks', 'Seasoned chicken breast', 'Something else',
];
if (!in_array($subject, $allowedSubjects, true)) {
    $subject = 'Something else';
}

if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9+()\-\s]{6,30}$/', $phone)) {
    reply(422, ['ok' => false, 'error' => 'Please fill in your name, phone, a valid email and a message.']);
}

$body = "New enquiry from aroosfoods.com\n\n"
      . "Name:    {$name}\n"
      . "Phone:   {$phone}\n"
      . "Email:   {$email}\n"
      . "Topic:   {$subject}\n\n"
      . "Message:\n{$message}\n";

$headers = [
    'From: Al Aroos Website <' . FROM_EMAIL . '>',
    'Reply-To: ' . $email,
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: aroosfoods-contact',
];

$sent = mail(TO_EMAIL, '=?UTF-8?B?' . base64_encode("Website enquiry: {$subject}") . '?=', $body, implode("\r\n", $headers), '-f' . FROM_EMAIL);

if (!$sent) {
    reply(500, ['ok' => false, 'error' => 'Sorry, the message could not be sent. Please call or WhatsApp us instead.']);
}

$hits[] = $now;
@file_put_contents($file, json_encode(array_values($hits)), LOCK_EX);
reply(200, ['ok' => true]);
