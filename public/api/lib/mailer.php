<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

require_once dirname(__DIR__) . '/vendor/autoload.php';

function loadMailConfig(): array
{
    $paths = [
        dirname(__DIR__, 3) . '/private/site-mail.php',
        __DIR__ . '/../config.local.php',
    ];

    foreach ($paths as $path) {
        if (is_readable($path)) {
            $config = require $path;
            if (is_array($config)) {
                return $config;
            }
        }
    }

    return [];
}

function renderTemplate(string $filename, array $vars): string
{
    $filename = sanitizeTemplateFilename($filename);
    $path = dirname(__DIR__) . '/templates/' . $filename;
    if (!is_readable($path)) {
        throw new RuntimeException('Email template not found: ' . $filename);
    }

    $html = file_get_contents($path);
    if ($html === false) {
        throw new RuntimeException('Could not read template: ' . $filename);
    }

    foreach ($vars as $key => $value) {
        $html = str_replace('{{' . $key . '}}', (string) $value, $html);
    }

    return $html;
}

function sanitizeTemplateFilename(string $filename): string
{
    $basename = basename($filename);
    if (!preg_match('/^[a-zA-Z0-9._-]+\.html$/', $basename)) {
        throw new RuntimeException('Invalid template filename.');
    }

    return $basename;
}

/**
 * Pick notification/autoreply template for a form.
 * 1. Explicit mapping in config forms[form_type][notification|autoreply]
 * 2. Convention: {kind}-{form_type}.html if the file exists
 * 3. Fallback: {kind}.html
 */
function resolveTemplateForForm(array $config, string $formType, string $kind): string
{
    if (!in_array($kind, ['notification', 'autoreply'], true)) {
        throw new RuntimeException('Unknown template kind.');
    }

    $forms = $config['forms'] ?? [];
    if (!empty($forms[$formType][$kind])) {
        return sanitizeTemplateFilename((string) $forms[$formType][$kind]);
    }

    $convention = sanitizeTemplateFilename("{$kind}-{$formType}.html");
    if (is_readable(dirname(__DIR__) . '/templates/' . $convention)) {
        return $convention;
    }

    return sanitizeTemplateFilename("{$kind}.html");
}

/** @return list<string> */
function allowedFormTypes(array $config): array
{
    $configured = array_keys($config['forms'] ?? []);

    return array_values(array_unique(array_merge(['contact', 'referral'], $configured)));
}

function getFormMailSettings(array $config, string $formType): array
{
    $fromName = (string) ($config['from_name'] ?? 'Site');

    $defaults = [
        'contact' => [
            'source_label' => 'Contact form',
            'subject' => "New enquiry — {$fromName}",
            'autoreply_subject' => "We received your message — {$fromName}",
            'send_autoreply' => false,
        ],
        'referral' => [
            'source_label' => 'Provider referral',
            'subject' => 'New patient referral — Hawaiian Smiles Orthodontics',
            'autoreply_subject' => 'We received your referral — Hawaiian Smiles Orthodontics',
            'send_autoreply' => false,
            'notify_to' => [
                'oahusc@hawaiiansmilesortho.com',
                'records@hawaiiansmilesortho.com',
            ],
        ],
    ];

    $base = $defaults[$formType] ?? [
        'source_label' => $formType,
        'subject' => "New submission — {$fromName}",
        'autoreply_subject' => "Thank you for contacting {$fromName}",
        'send_autoreply' => false,
    ];

    $custom = $config['forms'][$formType] ?? [];
    $merged = array_merge($base, array_intersect_key($custom, $base));

    if (array_key_exists('send_autoreply', $custom)) {
        $merged['send_autoreply'] = (bool) $custom['send_autoreply'];
    } elseif (array_key_exists('send_autoreply', $config)) {
        $merged['send_autoreply'] = (bool) $config['send_autoreply'];
    } else {
        $merged['send_autoreply'] = false;
    }

    $merged['notify_to'] = withPracticeRecipients($merged['notify_to'] ?? $config['notify_to'] ?? '');

    return $merged;
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Outbound From address. Config from_email is ignored so the practice mailbox is not the sender. */
function notificationFromEmail(): string
{
    return 'no-reply@hawaiiansmilesortho.com';
}

/** @return list<string> */
function practiceNotificationRecipients(): array
{
    return [
        'oahusc@hawaiiansmilesortho.com',
        'records@hawaiiansmilesortho.com',
    ];
}

/**
 * Practice inboxes plus any extra addresses from config.
 * A live notify_to that lists only one inbox still copies the other.
 *
 * @return list<string>
 */
function withPracticeRecipients(string|array $notifyTo): array
{
    return array_values(array_unique(array_merge(
        parseEmailList($notifyTo),
        practiceNotificationRecipients(),
    )));
}

/** Always PHP mail(). SMTP settings in the mail config are ignored. */
function configureMailer(PHPMailer $mail, array $config): void
{
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->isMail();
}

/** @return list<string> */
function parseEmailList(string|array $value): array
{
    $raw = is_array($value) ? $value : preg_split('/\s*,\s*/', trim($value));

    $emails = [];
    foreach ($raw as $item) {
        $item = trim((string) $item);
        if ($item !== '' && filter_var($item, FILTER_VALIDATE_EMAIL)) {
            $emails[] = $item;
        }
    }

    return $emails;
}

/**
 * BCC on every form notification. Used when the mail config has no `bcc` key,
 * so production secrets outside the repo still copy these addresses.
 *
 * @return list<string>
 */
function defaultNotificationBcc(): array
{
    return [
        'nate@newpatientgroup.com',
        'verifybu@webpro.com',
    ];
}

/** @return list<string> */
function notificationBcc(array $config): array
{
    if (array_key_exists('bcc', $config)) {
        return parseEmailList($config['bcc']);
    }

    return defaultNotificationBcc();
}

function sendMail(array $config, string|array $to, string $toName, string $subject, string $htmlBody, ?string $replyTo = null, ?string $replyToName = null, string|array|null $bcc = null): void
{
    $mail = new PHPMailer(true);
    $recipients = parseEmailList($to);

    if ($recipients === []) {
        throw new RuntimeException('No valid recipient addresses.');
    }

    try {
        configureMailer($mail, $config);

        $fromEmail = notificationFromEmail();
        $mail->setFrom($fromEmail, (string) ($config['from_name'] ?? 'Hawaiian Smiles Orthodontics'));
        $mail->Sender = $fromEmail;
        foreach ($recipients as $index => $address) {
            $mail->addAddress($address, $index === 0 ? $toName : '');
        }

        if ($bcc !== null) {
            foreach (parseEmailList($bcc) as $address) {
                if (!in_array($address, $recipients, true)) {
                    $mail->addBCC($address);
                }
            }
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));

        if ($replyTo) {
            $mail->addReplyTo($replyTo, $replyToName ?? '');
        }

        $mail->send();
    } catch (MailException $e) {
        error_log('PHPMailer error: ' . $mail->ErrorInfo);
        throw new RuntimeException('Failed to send email.');
    }
}

function getClientIp(): string
{
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($parts[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }

    return 'unknown';
}

function checkRateLimit(string $ip, array $config): bool
{
    $window = (int) ($config['rate_limit_seconds'] ?? 60);
    $max = (int) ($config['rate_limit_max'] ?? 5);
    $dir = sys_get_temp_dir() . '/site-forms-rate-limit';

    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return true;
    }

    $file = $dir . '/' . hash('sha256', $ip);
    $now = time();
    $hits = [];

    if (is_readable($file)) {
        $raw = file_get_contents($file);
        if ($raw !== false) {
            $hits = array_filter(
                array_map('intval', explode("\n", trim($raw))),
                static fn(int $ts) => ($now - $ts) < $window,
            );
        }
    }

    if (count($hits) >= $max) {
        return false;
    }

    $hits[] = $now;
    file_put_contents($file, implode("\n", $hits), LOCK_EX);

    return true;
}

function verifyRecaptcha(string $token, string $secret, float $minScore, string $remoteIp): bool
{
    if ($token === '') {
        return false;
    }

    $response = file_get_contents('https://www.google.com/recaptcha/api/siteverify?' . http_build_query([
        'secret' => $secret,
        'response' => $token,
        'remoteip' => $remoteIp,
    ]));

    if ($response === false) {
        return false;
    }

    $result = json_decode($response, true);
    if (!is_array($result) || empty($result['success'])) {
        return false;
    }

    return (float) ($result['score'] ?? 0) >= $minScore;
}
