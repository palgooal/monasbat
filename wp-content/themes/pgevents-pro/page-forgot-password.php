<?php
defined('ABSPATH') || exit;

$default_redirect = home_url('/login/');
$requested_redirect = isset($_REQUEST['redirect_to']) ? wp_unslash($_REQUEST['redirect_to']) : '';
$redirect_to = $requested_redirect ? wp_validate_redirect($requested_redirect, $default_redirect) : $default_redirect;

if (is_user_logged_in()) {
    wp_safe_redirect(home_url('/dashboard/'));
    exit;
}

$lost_error = '';
$lost_notice = '';
$user_login_value = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nonce = isset($_POST['pge_lost_nonce']) ? sanitize_text_field(wp_unslash($_POST['pge_lost_nonce'])) : '';
    $user_login_value = isset($_POST['user_login']) && is_string($_POST['user_login']) ? sanitize_text_field(wp_unslash($_POST['user_login'])) : '';

    if (isset($_POST['redirect_to'])) {
        $posted_redirect = wp_unslash($_POST['redirect_to']);
        $redirect_to = $posted_redirect ? wp_validate_redirect($posted_redirect, $default_redirect) : $default_redirect;
    }

    if (!$nonce || !wp_verify_nonce($nonce, 'pge_lost_password_action')) {
        $lost_error = 'انتهت الجلسة، أعد المحاولة.';
    } elseif (!is_email($user_login_value)) {
        $lost_error = 'يرجى إدخال بريد إلكتروني صالح.';
    } else {
        $result = retrieve_password($user_login_value);

        // Conceal account lookup failures only; never mask transport or policy errors.
        $lookup_only_error = is_wp_error($result)
            && !array_diff($result->get_error_codes(), ['invalid_email', 'invalidcombo']);
        if (is_wp_error($result) && in_array('pge_password_request_limited', $result->get_error_codes(), true)) {
            $lost_error = $result->get_error_message('pge_password_request_limited');
        } elseif (is_wp_error($result) && !$lookup_only_error) {
            $lost_error = 'تعذر إكمال طلب رابط كلمة المرور حاليًا. حاول لاحقًا، أو تواصل مع الدعم إذا استمرت المشكلة.';
        } else {
            $lost_notice = 'إذا كان البريد مرتبطًا بحساب، فستصلك رسالة تحتوي على تعليمات تعيين كلمة المرور.';
            $user_login_value = '';
        }
    }
}

get_header();
?>

<div class="min-h-screen bg-background font-arabic text-foreground" dir="rtl">

    <main class="mx-auto flex min-h-screen max-w-2xl items-center justify-center px-4 py-16 sm:px-6">
        <section class="w-full max-w-[560px]">
            <div class="rounded-[28px] border border-border bg-white px-6 py-10 shadow-sm sm:px-12 sm:py-12">
                <div class="text-center">
                    <div>
                        <h1 class="text-2xl font-extrabold leading-tight sm:text-3xl">إنشاء أو استعادة كلمة المرور</h1>
                        <p id="password-help" class="mt-3 text-base leading-relaxed text-foreground/70">
                            سواء كانت هذه زيارتك الأولى إلى حلوة أو نسيت كلمة مرورك، أدخل بريدك الإلكتروني المرتبط بحسابك وسنرسل لك رابطًا لتعيين كلمة المرور.
                        </p>
                    </div>
                </div>

                <?php if ($lost_notice): ?>
                    <div role="status" class="mt-4 rounded-2xl bg-emerald-50 p-3 text-sm font-semibold text-emerald-800 ring-1 ring-emerald-200">
                        <?php echo esc_html($lost_notice); ?>
                    </div>
                <?php endif; ?>

                <?php if ($lost_error): ?>
                    <div id="password-error" role="alert" class="mt-4 rounded-2xl bg-rose-50 p-3 text-sm font-semibold text-rose-800 ring-1 ring-rose-200">
                        <?php echo esc_html($lost_error); ?>
                    </div>
                <?php endif; ?>

                <form class="mt-6 space-y-4" action="<?php echo esc_url(home_url('/forgot-password/')); ?>" method="post" novalidate>
                    <div>
                        <label for="user_login" class="text-base font-bold text-foreground">البريد الإلكتروني</label>
                        <input
                            id="user_login"
                            name="user_login"
                            type="email"
                            dir="ltr"
                            autocomplete="email"
                            aria-describedby="password-help<?php echo $lost_error ? ' password-error' : ''; ?>"
                            value="<?php echo esc_attr($user_login_value); ?>"
                            class="mt-2 h-14 w-full rounded-2xl border border-border bg-white px-4 text-base text-foreground placeholder:text-foreground/70 focus:border-primary"
                            placeholder="example@email.com"
                            required />
                    </div>

                    <input type="hidden" name="redirect_to" value="<?php echo esc_attr($redirect_to); ?>" />
                    <?php wp_nonce_field('pge_lost_password_action', 'pge_lost_nonce'); ?>

                    <button
                        type="submit"
                        class="flex h-14 w-full items-center justify-center rounded-2xl bg-primary px-5 text-base font-bold text-white hover:bg-primary-hover">
                        إرسال رابط كلمة المرور
                    </button>
                </form>

                <div class="mt-6 text-center">
                    <p class="text-sm text-foreground/70">
                        <a href="<?php echo esc_url(wp_login_url($redirect_to)); ?>" class="inline-block rounded-md py-2 font-semibold text-primary-text underline">
                            العودة إلى تسجيل الدخول
                        </a>
                    </p>
                </div>
            </div>
        </section>
    </main>
</div>

<?php get_footer(); ?>
