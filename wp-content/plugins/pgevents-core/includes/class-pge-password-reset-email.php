<?php
defined('ABSPATH') || exit;

/** Presentation only: Core owns the recipient, key, delivery and failure handling. */
final class PGE_Password_Reset_Email
{
    public static function register()
    {
        add_filter('retrieve_password_notification_email', [self::class, 'filter'], 10, 4);
    }

    public static function filter($email, $key, $user_login, $user_data)
    {
        // Preserve Core's fallback behavior if an earlier filter returns a non-array.
        if (!is_array($email)) {
            return $email;
        }
        // Match Core's parameter order: login must not be last (trailing periods).
        $url = network_site_url(
            'wp-login.php?login=' . rawurlencode($user_login) . '&key=' . rawurlencode($key) . '&action=rp',
            'login'
        ) . '&wp_lang=' . rawurlencode(get_user_locale($user_data));
        $email['subject'] = 'تعيين كلمة المرور لحسابك في حلوة 🔐';
        $email['message'] = self::body($url);
        $email['headers'] = self::html_headers($email['headers'] ?? '');
        return $email;
    }

    private static function html_headers($headers)
    {
        $result = [];
        $skip_continuation = false;
        // WordPress accepts a newline-delimited string or an array of header lines.
        foreach (is_array($headers) ? $headers : [$headers] as $header) {
            foreach (preg_split('/\r\n|\r|\n/', (string) $header) as $line) {
                if ($line === '') {
                    continue;
                }
                if (preg_match('/^[ \t]/', $line)) {
                    if (!$skip_continuation && $result) {
                        // Unfold valid existing headers, never retain a second content type.
                        $result[count($result) - 1] .= ' ' . trim($line);
                    }
                    continue;
                }
                $skip_continuation = (bool) preg_match('/^Content-Type\s*:/i', $line);
                if (!$skip_continuation && preg_match('/^[!#$%&\x27*+.^_`|~0-9A-Za-z-]+:/', $line)) {
                    $result[] = $line;
                }
            }
        }
        $result[] = 'Content-Type: text/html; charset=UTF-8';
        return $result;
    }

    private static function body($url)
    {
        $url_attr = esc_url($url);
        ob_start();
        ?>
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>تعيين كلمة المرور</title>
</head>
<body dir="rtl" style="margin:0;padding:0;background-color:#f7f3ee;font-family:Tahoma,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f7f3ee;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background-color:#ffffff;border-radius:16px;overflow:hidden;">
<tr><td style="padding:28px 24px 12px;text-align:right;color:#394150;font-size:15px;line-height:1.8;">
<h1 style="margin:0 0 20px;font-size:22px;line-height:1.5;color:#222a39;">تعيين كلمة المرور 🔐</h1>
<p style="margin:0 0 12px;">أهلًا بك في حلوة،</p>
<p style="margin:0 0 16px;">تلقّينا طلبًا لإنشاء أو استعادة كلمة المرور الخاصة بحسابك في حلوة.</p>
<p style="margin:0 0 20px;">لتعيين كلمة مرور جديدة، اضغط على الزر التالي:</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
<tr><td align="center" style="background-color:#B83F58;border-radius:12px;">
<a href="<?php echo $url_attr; ?>" style="display:block;padding:14px 16px;color:#ffffff;text-decoration:none;font-size:16px;line-height:1.5;font-weight:bold;">تعيين كلمة المرور</a>
</td></tr></table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f7f3ee;border-radius:12px;margin:0 0 24px;">
<tr><td style="padding:16px;text-align:right;color:#394150;font-size:14px;line-height:1.8;">
<h2 style="margin:0 0 8px;color:#222a39;font-size:16px;">حفاظًا على أمان حسابك</h2>
<p style="margin:0;">إذا لم تطلب إنشاء أو استعادة كلمة المرور، يمكنك تجاهل هذه الرسالة، وستبقى كلمة مرورك الحالية دون تغيير.</p>
</td></tr></table>
<p style="margin:0 0 16px;">نتمنى لك تجربة جميلة مع حلوة.<br />فريق حلوة 🌸</p>
</td></tr>
<tr><td style="padding:16px 24px 24px;border-top:1px solid #e5dcd3;text-align:center;color:#B83F58;font-size:14px;line-height:1.8;">
<strong style="font-weight:bold;">حلوة</strong><br />
<a href="https://hilwah.net/" dir="ltr" style="color:#B83F58;text-decoration:underline;">hilwah.net</a>
</td></tr>
</table>
</td></tr></table>
</body>
</html>
        <?php
        return ob_get_clean();
    }
}
