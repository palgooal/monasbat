<?php
defined('ABSPATH') || exit;

/** Presentation only. Core owns the form, cookies, keys, validation and redirects. */
final class PGE_Password_Reset_Branding
{
    private static $completed = false;
    private static $request_errors;

    public static function register()
    {
        add_action('login_enqueue_scripts', [self::class, 'enqueue']);
        add_filter('login_headerurl', [self::class, 'header_url']);
        add_filter('login_headertext', [self::class, 'header_text']);
        add_filter('login_body_class', [self::class, 'body_class']);
        add_filter('login_display_language_dropdown', [self::class, 'language_dropdown']);
        add_filter('login_message', [self::class, 'message']);
        add_filter('login_messages', [self::class, 'messages']);
        add_action('lost_password', [self::class, 'capture_errors']);
        add_filter('login_errors', [self::class, 'errors']);
        add_action('after_password_reset', [self::class, 'completed'], 10, 0);
        add_filter('gettext', [self::class, 'translate'], 10, 3);
        add_filter('password_hint', [self::class, 'password_hint']);
        add_filter('register', [self::class, 'registration_link']);
        add_filter('login_link_separator', [self::class, 'navigation_separator']);
        add_filter('login_site_html_link', [self::class, 'site_link']);
    }

    private static function action()
    {
        // Read Core's normalized action, not an independent request dispatcher.
        return ($GLOBALS['pagenow'] ?? '') === 'wp-login.php' ? ($GLOBALS['action'] ?? '') : '';
    }

    private static function reset_screen()
    {
        return in_array(self::action(), ['rp', 'resetpass'], true);
    }

    private static function targeted()
    {
        return in_array(self::action(), ['rp', 'resetpass', 'lostpassword', 'retrievepassword'], true)
            || (self::action() === 'checkemail' && ($_GET['checkemail'] ?? '') === 'confirm');
    }

    private static function text($arabic, $english)
    {
        return is_rtl() ? $arabic : $english;
    }

    private static function neutral()
    {
        return self::text('إذا كان البريد مرتبطًا بحساب، فستصلك رسالة تحتوي على تعليمات تعيين كلمة المرور.', 'If the email is associated with an account, you will receive password setup instructions.');
    }

    public static function enqueue()
    {
        if (self::targeted()) {
            wp_enqueue_style('pge-password-reset', get_stylesheet_directory_uri() . '/assets/css/password-reset.css', ['login'], (string) filemtime(get_stylesheet_directory() . '/assets/css/password-reset.css'));
        }
    }

    public static function body_class($classes)
    {
        if (self::targeted()) {
            $classes[] = 'pge-password-reset';
        }
        return $classes;
    }

    public static function header_url($url)
    {
        return self::targeted() ? home_url('/') : $url;
    }

    public static function header_text($text)
    {
        if (!self::targeted()) {
            return $text;
        }
        $id = (int) get_theme_mod('custom_logo', 0);
        $url = $id && wp_attachment_is_image($id) ? wp_get_attachment_image_url($id, 'full') : false;
        // Never introduce a third-party logo request on a credential screen.
        if ($url && in_array(wp_parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)
            && wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url('/'), PHP_URL_HOST)
            && wp_parse_url($url, PHP_URL_SCHEME) === wp_parse_url(home_url('/'), PHP_URL_SCHEME)
            && wp_parse_url($url, PHP_URL_PORT) === wp_parse_url(home_url('/'), PHP_URL_PORT)) {
            return '<img src="' . esc_url($url) . '" alt="حلوة" />';
        }
        return 'حلوة';
    }

    public static function language_dropdown($show)
    {
        return self::reset_screen() ? false : $show;
    }

    public static function registration_link($link)
    {
        return self::targeted() ? '' : $link;
    }

    public static function navigation_separator($separator)
    {
        return self::targeted() ? '' : $separator;
    }

    public static function site_link($link)
    {
        return self::targeted() ? self::link('/', self::text('الانتقال إلى حلوة', 'Go to Hilwah')) : $link;
    }

    public static function completed()
    {
        // No password/user arguments accepted or stored. Never infer success from a URL.
        if (self::reset_screen() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            self::$completed = true;
        }
    }

    private static function link($path, $label, $primary = false)
    {
        return '<a class="' . ($primary ? 'button button-primary pge-reset-link' : 'pge-reset-link') . '" href="' . esc_url(home_url($path)) . '">' . esc_html($label) . '</a>';
    }

    public static function message($message)
    {
        if (!self::targeted()) {
            return $message;
        }
        if (self::reset_screen() && self::$completed) {
            return '<section class="pge-reset-intro pge-reset-success" role="status"><span class="pge-reset-success-icon" aria-hidden="true">✓</span><h2>' . esc_html(self::text('تم تعيين كلمة المرور بنجاح!', 'Your password has been reset!')) . '</h2><p>'
                . esc_html(self::text('أصبح بإمكانك الآن تسجيل الدخول إلى حسابك في حلوة باستخدام كلمة المرور الجديدة.', 'You can now sign in to Hilwah using your new password.')) . '</p>'
                . self::link('/login/', self::text('تسجيل الدخول', 'Log in'), true) . '</section>';
        }
        $title = self::reset_screen()
            ? self::text('تعيين كلمة المرور الجديدة', 'Set your new password')
            : self::text('إنشاء أو استعادة كلمة المرور', 'Create or recover your password');
        // Only Core's ordinary instructions lose their notice treatment. Keep
        // other messages and all WP_Error notices intact, including extensions.
        $instruction = self::reset_screen()
            ? 'Enter your new password below or generate one.'
            : 'Please enter your username or email address. You will receive an email message with instructions on how to reset your password.';
        if (in_array(self::action(), ['rp', 'resetpass', 'lostpassword', 'retrievepassword'], true)
            && trim(strip_tags($message)) === __($instruction)) {
            $message = '<p class="pge-reset-description">' . esc_html(__($instruction)) . '</p>';
        }
        return '<div class="pge-reset-intro"><h2>' . esc_html($title) . '</h2></div>' . $message;
    }

    public static function messages($messages)
    {
        // checkemail=confirm is not proof of delivery; use conditional wording.
        return self::targeted() && self::action() === 'checkemail' ? '<p>' . esc_html(self::neutral()) . '</p>' : $messages;
    }

    public static function capture_errors($errors)
    {
        if (self::targeted() && is_wp_error($errors)) {
            // Keep the reference read-only so later Core/extension errors are not lost.
            self::$request_errors = $errors;
        }
    }

    public static function errors($html)
    {
        if (!in_array(self::action(), ['lostpassword', 'retrievepassword'], true) || !is_wp_error(self::$request_errors)) {
            return $html;
        }
        $output = '';
        foreach (self::$request_errors->get_error_codes() as $code) {
            if (self::$request_errors->get_error_data($code) === 'message') {
                continue;
            }
            if (in_array($code, ['invalid_email', 'invalidcombo'], true)) {
                $output .= '<p>' . esc_html(self::neutral()) . '</p>';
            } elseif (in_array($code, ['expiredkey', 'invalidkey'], true)) {
                // Core derives these codes from the redirect query. They are not proof
                // of expiry/consumption. Preserve Core's form and offer neutral recovery.
                $output .= '<p>' . esc_html(self::text('إذا انتهت صلاحية الرابط أو استُخدم سابقًا أو لم يعد صالحًا، يمكنك طلب رابط جديد لإكمال العملية بأمان.', 'If the link has expired, was used, or is no longer valid, you can request a new link safely.')) . '</p>';
            } else {
                foreach (self::$request_errors->get_error_messages($code) as $message) {
                    $output .= '<p>' . wp_kses_post($message) . '</p>';
                }
            }
        }
        return $output !== '' ? $output : $html;
    }

    public static function translate($translated, $original, $domain)
    {
        if (!self::targeted() || $domain !== 'default' || !is_rtl()) {
            return $translated;
        }
        $labels = ['Log in' => 'العودة إلى تسجيل الدخول'];
        if (in_array(self::action(), ['lostpassword', 'retrievepassword'], true)) {
            $labels += [
                'Please enter your username or email address. You will receive an email message with instructions on how to reset your password.' => 'أدخل بريدك الإلكتروني أو اسم المستخدم لطلب رابط جديد لتعيين كلمة المرور.',
                'Username or Email Address' => 'البريد الإلكتروني أو اسم المستخدم',
                'Get New Password' => 'إرسال رابط كلمة المرور',
            ];
        }
        if (self::reset_screen()) {
            $labels += [
                'Reset Password' => 'تعيين كلمة المرور الجديدة',
                'New password' => 'كلمة المرور الجديدة',
                'Generate Password' => 'توليد كلمة مرور قوية',
                'Save Password' => 'حفظ كلمة المرور',
                'Enter your new password below or generate one.' => 'أنشئ كلمة مرور قوية وآمنة لحسابك في حلوة.',
            ];
        }
        return $labels[$original] ?? $translated;
    }

    public static function password_hint($hint)
    {
        return self::reset_screen() ? self::text('يُفضّل استخدام 12 رمزًا على الأقل، مع الجمع بين الأحرف الكبيرة والصغيرة والأرقام والرموز.', 'We recommend at least 12 characters, combining uppercase and lowercase letters, numbers and symbols.') : $hint;
    }
}

PGE_Password_Reset_Branding::register();
