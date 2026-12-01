<?php
/**
 * Copy to config.local.php for local testing, or to ~/private/site-mail.php
 * on the server (outside public_html). lib/mailer.php reads that path first.
 * Never commit real credentials.
 *
 * Mail transport: always PHP mail() on the host. SMTP settings are ignored.
 * The handler sends From no-reply@hawaiiansmilesortho.com even if from_email differs.
 */
return [
    'recaptcha_secret' => 'YOUR_RECAPTCHA_SECRET_KEY',
    'notify_to' => [
        'oahusc@hawaiiansmilesortho.com',
        'records@hawaiiansmilesortho.com',
    ],
    // Hidden copies of every form notification. Omit this key to use the
    // defaults in lib/mailer.php. Set to [] to send with no BCC.
    'bcc' => [
        'nate@newpatientgroup.com',
        'verifybu@webpro.com',
    ],
    'from_email' => 'no-reply@hawaiiansmilesortho.com',
    'from_name' => 'Hawaiian Smiles Orthodontics',
    'site_url' => 'https://hawaiiansmilesortho.com',
    'site_phone' => '(808) 247-6039',
    'site_phone_href' => '+18082476039',
    'timezone' => 'Pacific/Honolulu',

    // Ignored. Outbound mail always uses PHP mail().
    'smtp_host' => '',
    'smtp_port' => 587,
    'smtp_user' => '',
    'smtp_pass' => '',

    'forms' => [
        'contact' => [
            'subject' => 'New enquiry — Hawaiian Smiles Orthodontics',
            'notification' => 'notification-contact.html',
            // Autoreply disabled by default — set send_autoreply => true to enable.
        ],
        'referral' => [
            'subject' => 'New patient referral — Hawaiian Smiles Orthodontics',
            'notification' => 'notification-referral.html',
            'notify_to' => [
                'oahusc@hawaiiansmilesortho.com',
                'records@hawaiiansmilesortho.com',
            ],
            'send_autoreply' => false,
        ],
    ],

    'recaptcha_min_score' => 0.5,
    'rate_limit_seconds' => 60,
    'rate_limit_max' => 5,
];
