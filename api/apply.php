<?php
// Careers form → emails the applicant's details + CV to HR (Bluehost version of netlify/functions/apply.mjs).
// The Careers page posts here. Settings (mailbox + Zoho app password) come from api/config.php,
// which GitHub writes at publish time from repository secrets – it is never stored in the code.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out(int $status, array $body): void { http_response_code($status); echo json_encode($body); exit; }
function clean($v, int $max = 200): string { return mb_substr(trim(preg_replace('/[\r\n]+/', ' ', (string)($v ?? ''))), 0, $max); }
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

const MAX_BYTES = 4 * 1024 * 1024; // 4 MB
const OK_TYPES = [
  'pdf' => 'application/pdf',
  'doc' => 'application/msword',
  'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];
const FALLBACK_MSG = 'Sorry, we could not send your application right now. Please try again in a few minutes or e-mail hr@gvreddylawchambers.com.';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['ok' => false, 'error' => 'Method not allowed']);

// honeypot – real people never fill this hidden field
if (clean($_POST['company'] ?? '') !== '') out(200, ['ok' => true]);

$name = clean($_POST['name'] ?? '', 120);
$email = clean($_POST['email'] ?? '', 160);
$phone = clean($_POST['phone'] ?? '', 40);
$role = clean($_POST['role'] ?? '', 120);
$qualification = clean($_POST['qualification'] ?? '', 160);
$experience = clean($_POST['experience'] ?? '', 40);
$message = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 5000);
$cv = $_FILES['cv'] ?? null;
$hasCv = $cv && ($cv['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && ($cv['size'] ?? 0) > 0;

$missing = [];
if ($name === '') $missing[] = 'name';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $missing[] = 'a valid e-mail';
if (strlen(preg_replace('/\D/', '', $phone)) < 10) $missing[] = 'a valid mobile number';
if ($role === '') $missing[] = 'position';
if (!$hasCv) $missing[] = 'your CV';
if ($missing) out(400, ['ok' => false, 'error' => 'Please provide ' . implode(', ', $missing) . '.']);

$ext = strtolower(pathinfo((string)$cv['name'], PATHINFO_EXTENSION));
if (!isset(OK_TYPES[$ext])) out(400, ['ok' => false, 'error' => 'CV must be a PDF, DOC or DOCX file.']);
if ($cv['size'] > MAX_BYTES) out(400, ['ok' => false, 'error' => 'CV is larger than 4 MB. Please upload a smaller file.']);

$cfgFile = __DIR__ . '/config.php';
$cfg = is_file($cfgFile) ? (require $cfgFile) : [];
$user = $cfg['smtp_user'] ?? '';
$pass = $cfg['smtp_pass'] ?? '';
$host = $cfg['smtp_host'] ?? 'smtppro.zoho.com';
$to = $cfg['apply_to'] ?? 'hr@gvreddylawchambers.com';
if ($user === '' || $pass === '') out(500, ['ok' => false, 'error' => 'Applications are temporarily unavailable. Please e-mail hr@gvreddylawchambers.com.']);

// ---- build the email ----
$rows = [
  ['Name', $name], ['Email', $email], ['Mobile', $phone], ['Position', $role],
  ['Qualification', $qualification ?: '—'], ['Experience', $experience ? "$experience years" : '—'],
];
$trs = '';
foreach ($rows as [$k, $v]) $trs .= '<tr><td style="color:#666;padding-right:18px">' . $k . '</td><td><strong>' . esc($v) . '</strong></td></tr>';
$html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222">'
  . '<h2 style="color:#1b2f55;margin:0 0 12px">New job application – ' . esc($role) . '</h2>'
  . '<table cellpadding="6" style="border-collapse:collapse">' . $trs . '</table>'
  . '<h3 style="color:#1b2f55;margin:20px 0 6px">Cover note</h3>'
  . '<p style="white-space:pre-wrap;margin:0">' . esc($message ?: '—') . '</p>'
  . '<p style="color:#888;font-size:12px;margin-top:24px">CV attached. Sent from the Careers form on gvreddylawchambers.com. Reply to this e-mail to respond to the applicant.</p></div>';
$text = implode("\n", array_map(fn($r) => "$r[0]: $r[1]", $rows)) . "\n\nCover note:\n" . ($message ?: '—') . "\n\nCV attached.";

$safeName = trim(preg_replace('/\s+/', '-', trim(preg_replace('/[^A-Za-z0-9 ]+/', '', $name))), '-') ?: 'Applicant';
$file = "CV-$safeName.$ext";
$data = file_get_contents($cv['tmp_name']);
if ($data === false) out(500, ['ok' => false, 'error' => FALLBACK_MSG]);

$hdr = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
$b1 = 'b1_' . bin2hex(random_bytes(8));
$b2 = 'b2_' . bin2hex(random_bytes(8));
$subject = $hdr("Job application: $role – $name");
$headers = [
  'From: ' . $hdr('GVR Website – Careers') . " <$user>",
  'Reply-To: ' . $hdr($name) . " <$email>",
  'MIME-Version: 1.0',
  "Content-Type: multipart/mixed; boundary=\"$b1\"",
];
$body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n"
  . "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
  . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n"
  . "--$b2--\r\n"
  . "--$b1\r\nContent-Type: " . OK_TYPES[$ext] . "; name=\"$file\"\r\nContent-Disposition: attachment; filename=\"$file\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
  . chunk_split(base64_encode($data)) . "\r\n--$b1--\r\n";

// ---- send through Zoho SMTP (SSL, port 465) ----
function smtp_send(string $host, string $user, string $pass, string $to, string $subject, array $headers, string $body): bool {
  $s = @stream_socket_client("ssl://$host:465", $errno, $errstr, 20);
  if (!$s) { error_log("apply.php: SMTP connect failed: $errstr"); return false; }
  stream_set_timeout($s, 20);
  $read = function () use ($s): string { $r = ''; while (($l = fgets($s, 515)) !== false) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
  $cmd = function (string $c, string $expect) use ($s, $read): bool { if ($c !== '') fwrite($s, $c . "\r\n"); $r = $read(); if (strpos($r, $expect) !== 0) { error_log('apply.php: SMTP unexpected reply: ' . trim($r)); return false; } return true; };
  $ok = $cmd('', '220')
    && $cmd('EHLO gvreddylawchambers.com', '250')
    && $cmd('AUTH LOGIN', '334')
    && $cmd(base64_encode($user), '334')
    && $cmd(base64_encode($pass), '235')
    && $cmd("MAIL FROM:<$user>", '250')
    && $cmd("RCPT TO:<$to>", '250')
    && $cmd('DATA', '354');
  if ($ok) {
    $msg = "To: <$to>\r\nSubject: $subject\r\nDate: " . date('r') . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $msg = preg_replace('/^\./m', '..', $msg); // dot-stuffing
    fwrite($s, $msg . "\r\n.\r\n");
    $ok = $cmd('', '250');
  }
  @fwrite($s, "QUIT\r\n");
  fclose($s);
  return $ok;
}

$sent = smtp_send($host, $user, $pass, $to, $subject, $headers, $body);
// fallback: the hosting server's own mail system
if (!$sent) $sent = @mail($to, $subject, $body, implode("\r\n", $headers), '-f' . $user);
if (!$sent) out(502, ['ok' => false, 'error' => FALLBACK_MSG]);
out(200, ['ok' => true]);
