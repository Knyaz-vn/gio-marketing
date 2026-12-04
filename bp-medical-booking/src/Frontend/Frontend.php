<?php
declare(strict_types=1);

namespace BPMedical\Booking\Frontend;

use BPMedical\Booking\Plugin;
use BPMedical\Booking\Security\Turnstile;

/**
 * Підключення запису на сайті:
 *  - окрема сторінка /zapys/ без теми сайту (BookingPage), діплінки ?doctor=slug, ?specialty=slug, ?entry=header;
 *  - шорткод [bp_booking doctor="slug" specialty="slug" entry="doctor_page" mode="inline|button" label="..."];
 *  - блок "bp/booking" (Gutenberg);
 *  - глобально (load_globally): кнопки .bp-booking-open і тригери Popup Maker #popmake-13597 ведуть на
 *    сторінку запису (button_mode=page) або відкривають модалку (button_mode=modal); збереження UTM/click id на 90 днів.
 */
final class Frontend
{
    public const QUERY_VAR = 'bpmb_booking_page';

    private Plugin $p;

    public function __construct(Plugin $p)
    {
        $this->p = $p;
    }

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'assets']);
        add_shortcode('bp_booking', [$this, 'shortcode']);
        add_action('init', [$this, 'block']);
        add_action('init', [$this, 'rewrite']);
        add_filter('query_vars', static function (array $vars): array {
            $vars[] = self::QUERY_VAR;
            return $vars;
        });
        add_action('template_redirect', [$this, 'maybeRenderPage'], 0);
        // Автоматична кнопка «Записатись онлайн» над формами Contact Form 7 у контенті сторінок і статей.
        add_filter('do_shortcode_tag', [$this, 'autoCtaForShortcode'], 10, 2);
        add_filter('elementor/widget/render_content', [$this, 'autoCtaForElementorWidget'], 10, 2);
    }

    /** Чи вже є на сторінці кнопка/віджет запису (ручний шорткод) або автоматична кнопка. */
    private bool $ctaShown = false;

    /** @param mixed $output */
    public function autoCtaForShortcode($output, string $tag)
    {
        if (!in_array($tag, ['contact-form-7', 'contact-form'], true) || !is_string($output) || !$this->autoCtaAllowed()) {
            return $output;
        }
        return $this->autoCta() . $output;
    }

    /**
     * Запасний шлях для Elementor-віджетів CF7, які виводять форму без шорткоду.
     *
     * @param mixed $content
     * @param mixed $widget
     */
    public function autoCtaForElementorWidget($content, $widget)
    {
        if (!is_string($content) || strpos($content, 'wpcf7') === false || strpos($content, 'bpb-auto-cta') !== false
            || !is_object($widget) || !method_exists($widget, 'get_name') || stripos((string) $widget->get_name(), 'form') === false
            || !$this->autoCtaAllowed()) {
            return $content;
        }
        return $this->autoCta() . $content;
    }

    /**
     * Кнопка додається один раз на сторінку, лише в основному контенті сторінки/статті:
     * не в попапах (Popup Maker, JetPopup, збережені секції), не в шапці/футері, не в редакторі Elementor,
     * і не там, де вже стоїть ручний шорткод [bp_booking].
     */
    private function autoCtaAllowed(): bool
    {
        if ($this->ctaShown || !$this->p->config()->get('auto_cta_forms') || !$this->p->widgetVisible()
            || is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || is_feed()
            || !(is_singular() || is_front_page())) {
            return false;
        }
        if (class_exists('Elementor\\Plugin')) {
            $el = \Elementor\Plugin::$instance;
            if ((isset($el->editor) && $el->editor->is_edit_mode()) || (isset($el->preview) && $el->preview->is_preview_mode())) {
                return false;
            }
            $doc = isset($el->documents) ? $el->documents->get_current() : null;
            if ($doc) {
                $type = (string) $doc->get_name();
                if (!in_array($type, ['wp-page', 'wp-post', 'page', 'post'], true) && strpos($type, 'single') === false) {
                    return false; // попап, секція, шапка, футер, listing
                }
            } elseif (!in_the_loop()) {
                return false; // форма поза основним контентом (наприклад, попап у футері)
            }
        } elseif (!in_the_loop()) {
            return false;
        }
        $id = (int) get_queried_object_id();
        if ($id > 0) {
            $raw = (string) get_post_field('post_content', $id) . (string) get_post_meta($id, '_elementor_data', true);
            if (strpos($raw, 'bp_booking') !== false || strpos($raw, 'bp\/booking') !== false || strpos($raw, 'wp:bp/booking') !== false) {
                return false;
            }
        }
        return true;
    }

    private function autoCta(): string
    {
        $this->ctaShown = true;
        $atts = ['mode' => 'button', 'entry' => 'form_auto', 'label' => (string) ($this->p->config()->get('auto_cta_label') ?: 'Записатись онлайн')];
        $atts['doctor'] = $this->doctorForCurrentPage();
        if ($atts['doctor'] === '') {
            $atts['specialty'] = $this->specialtyForCurrentPage();
            if ($atts['specialty'] === '') {
                $atts['specialty'] = $this->specialtyFromTitle();
            }
        }
        $btn = $this->shortcode($atts);
        return $btn === '' ? '' : '<div class="bpb-auto-cta" style="text-align:center;margin:0 0 18px">' . $btn . '</div>';
    }

    /** Розділ за заголовком статті/сторінки (з переходом до батьківського, якщо в розділі немає онлайн-запису). */
    private function specialtyFromTitle(): string
    {
        $id = (int) get_queried_object_id();
        if ($id <= 0 || is_front_page()) {
            return '';
        }
        $c = $this->p->catalog();
        $sid = \BPMedical\Booking\Core\TopicMatcher::specialtyFor((string) get_the_title($id), $c->specialties());
        if ($sid === '') {
            return '';
        }
        $s = $c->findSpecialty($sid);
        if ($s === null) {
            return '';
        }
        if (!$c->bookableDoctorsForSpecialty((string) $s['id']) && !empty($s['parent_id'])) {
            $parent = $c->findSpecialty((string) $s['parent_id']);
            if ($parent && $c->bookableDoctorsForSpecialty((string) $parent['id'])) {
                $s = $parent;
            }
        }
        return $c->bookableDoctorsForSpecialty((string) $s['id']) ? (string) ($s['slug'] ?? $s['id']) : '';
    }

    /** Правило /zapys/ → окрема сторінка запису. Правила перебудовуються, лише коли змінився slug. */
    public function rewrite(): void
    {
        $cfg = $this->p->config();
        if (!$cfg->get('booking_page_enabled')) {
            return;
        }
        $slug = (string) $cfg->get('booking_page_slug');
        add_rewrite_rule('^' . preg_quote($slug, '#') . '/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top');
        $key = $slug . '|' . BPMB_VERSION;
        if (get_option('bpmb_rewrite_key') !== $key) {
            // Після init інших плагінів, щоб не загубити їхні правила.
            add_action('wp_loaded', static function () use ($key): void {
                flush_rewrite_rules(false);
                update_option('bpmb_rewrite_key', $key, true);
            });
        }
    }

    public function maybeRenderPage(): void
    {
        if (!get_query_var(self::QUERY_VAR) || !$this->p->config()->get('booking_page_enabled')) {
            return;
        }
        if (!$this->p->widgetVisible()) {
            // Тестовий режим: для відвідувачів сторінки не існує.
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
            return;
        }
        (new BookingPage($this->p, $this))->render();
        exit;
    }

    /** @return array<string, mixed> window.BPMB_CONFIG */
    public function widgetConfig(): array
    {
        $cfg = $this->p->config();
        $page = (bool) $cfg->get('booking_page_enabled');
        return [
            'api' => esc_url_raw(rest_url(Plugin::REST_NS)),
            'privacyUrl' => $cfg->get('privacy_url'),
            'popupId' => (string) $cfg->get('intercept_popup_id'),
            'phone' => $cfg->get('callback_phone'),
            'cssUrl' => Plugin::assetUrl('assets/widget/booking.css'),
            // Turnstile не гарантує роботу всередині Shadow DOM, тож з ним віджет рендериться без ізоляції.
            'shadow' => !Turnstile::enabled((string) $cfg->get('turnstile_site_key')),
            'testMode' => (bool) $cfg->get('test_mode'),
            'demo' => $this->p->calendarMode() !== 'google',
            'nonce' => $cfg->get('test_mode') ? wp_create_nonce('wp_rest') : null,
            'buttonMode' => $page && $cfg->get('button_mode') === 'page' ? 'page' : 'modal',
            'pageUrl' => $page ? $this->p->bookingPageUrl() : null,
        ];
    }

    public function assets(): void
    {
        if (!$this->p->widgetVisible()) {
            return; // тестовий режим: звичайні відвідувачі не отримують ні віджета, ні скриптів
        }
        wp_register_script('bpmb-widget', plugins_url('assets/widget/booking.js', BPMB_FILE), [], Plugin::assetVersion('assets/widget/booking.js'), true);
        wp_add_inline_script('bpmb-widget', 'window.BPMB_CONFIG=' . wp_json_encode($this->widgetConfig()) . ';', 'before');
        if ($this->p->config()->get('load_globally')) {
            $this->enqueue();
        }
    }

    public function enqueue(): void
    {
        wp_enqueue_script('bpmb-widget');
    }

    /** @param array<string, string>|string $atts */
    public function shortcode($atts): string
    {
        $a = shortcode_atts(['doctor' => '', 'specialty' => '', 'entry' => '', 'mode' => 'inline', 'label' => 'Записатися онлайн', 'style' => 'filled'], (array) $atts, 'bp_booking');
        if (!$this->p->widgetVisible()) {
            return '';
        }
        if ($a['entry'] !== 'header') {
            $this->ctaShown = true; // ручна кнопка/віджет: автоматична над формою вже не потрібна
        }
        if ($a['entry'] === 'form_auto') {
            // автоматична кнопка: розділ уже визначено; порожній = усі лікарі
        } elseif ($a['doctor'] === '' && $a['specialty'] === '' && in_array($a['entry'], ['', 'doctor_page', 'specialty_page'], true)) {
            // Один шорткод для шаблонів: на сторінці лікаря веде до цього лікаря,
            // на сторінці розділу (/departments/...) до цього розділу. У шапці (entry="header") не визначаємо.
            $a['doctor'] = $this->doctorForCurrentPage();
            if ($a['doctor'] !== '') {
                $a['entry'] = $a['entry'] ?: 'doctor_page';
            } else {
                $a['specialty'] = $this->specialtyForCurrentPage();
                if ($a['specialty'] !== '') {
                    $a['entry'] = $a['entry'] ?: 'specialty_page';
                }
            }
        }
        $this->enqueue();
        $data = '';
        foreach (['doctor', 'specialty', 'entry'] as $k) {
            if ($a[$k] !== '') {
                $data .= ' data-' . $k . '="' . esc_attr($a[$k]) . '"';
            }
        }
        if ($a['mode'] === 'button') {
            // Звичайне посилання на сторінку запису: працює навіть без JS; у режимі modal JS відкриє вікно.
            $href = $this->p->config()->get('booking_page_enabled')
                ? $this->p->bookingPageUrl(['doctor' => $a['doctor'], 'specialty' => $a['specialty'], 'entry' => $a['entry']])
                : '#';
            $class = 'bp-booking-open bpb-cta' . ($a['style'] === 'outline' ? ' bpb-cta-outline' : '');
            return self::buttonCss() . '<a href="' . esc_url($href) . '" class="' . $class . '"' . $data . '>' . esc_html($a['label']) . '</a>';
        }
        return '<div class="bp-booking"' . $data . '></div>';
    }

    /** Стилі кнопки шорткоду у фірмовому стилі сайту (один раз на сторінку, без залежності від JS). */
    private static function buttonCss(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        // Подвоєний клас (a.bpb-cta.bpb-cta) і !important на ключових властивостях: стилі теми/Elementor для посилань
        // у шапці й контенті мають вищу специфічність, ніж один клас.
        $b = 'a.bpb-cta.bpb-cta';
        return '<style id="bpmb-cta-css">'
            . $b . '{display:inline-flex!important;align-items:center;justify-content:center;box-sizing:border-box;min-height:44px;padding:10px 22px!important;margin:0;'
            . 'border:2px solid #d10000!important;border-radius:10px!important;background:#d10000!important;color:#fff!important;box-shadow:none!important;'
            . 'font-family:inherit;font-weight:700!important;font-size:12px!important;line-height:1.3!important;text-transform:uppercase!important;letter-spacing:2px!important;'
            . 'text-decoration:none!important;white-space:nowrap;cursor:pointer;transition:background-color .2s,color .2s}'
            . $b . ':hover,' . $b . ':focus-visible{background:#a80000!important;border-color:#a80000!important;color:#fff!important}'
            . $b . '.bpb-cta-outline{background:transparent!important;color:#d10000!important;border-width:1px!important}'
            . $b . '.bpb-cta-outline:hover,' . $b . '.bpb-cta-outline:focus-visible{background:#d10000!important;border-color:#d10000!important;color:#fff!important}'
            . $b . ':focus-visible{outline:3px solid rgba(209,0,0,.35);outline-offset:2px}'
            . '</style>';
    }

    /**
     * Розділ (спеціальність) для сторінок /departments/<slug>/... і статей розділу /departments/<slug>/<тема>/.
     * Якщо у найточнішого розділу немає лікарів з онлайн-записом, береться батьківський (трихолог → дерматолог).
     */
    private function specialtyForCurrentPage(): string
    {
        $path = trim(rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)), '/');
        $segs = $path === '' ? [] : explode('/', $path);
        $i = array_search('departments', $segs, true);
        if ($i === false) {
            $i = array_search('departments-2', $segs, true);
        }
        if ($i === false) {
            return '';
        }
        $segs = array_slice($segs, (int) $i + 1);
        $c = $this->p->catalog();
        $matches = [];
        for ($n = count($segs); $n >= 1; $n--) {
            $s = $c->findSpecialty(implode('/', array_slice($segs, 0, $n)));
            if ($s !== null) {
                $matches[] = $s;
            }
        }
        foreach ($matches as $s) {
            if ($c->bookableDoctorsForSpecialty((string) $s['id'])) {
                return (string) ($s['slug'] ?? $s['id']);
            }
            $parent = !empty($s['parent_id']) ? $c->findSpecialty((string) $s['parent_id']) : null;
            if ($parent && $c->bookableDoctorsForSpecialty((string) $parent['id'])) {
                return (string) ($parent['slug'] ?? $parent['id']);
            }
        }
        return $matches ? (string) ($matches[0]['slug'] ?? $matches[0]['id']) : '';
    }

    /** Slug лікаря, якщо поточна сторінка є його профілем (profile_url), інакше ''. */
    private function doctorForCurrentPage(): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = '/' . trim(rawurldecode($path), '/') . '/';
        foreach ($this->p->catalog()->doctors() as $d) {
            if (!$d['bookable'] || empty($d['profile_url'])) {
                continue;
            }
            $own = '/' . trim(rawurldecode((string) parse_url((string) $d['profile_url'], PHP_URL_PATH)), '/') . '/';
            if ($own !== '//' && $own === $path) {
                return (string) $d['slug'];
            }
        }
        return '';
    }

    public function block(): void
    {
        if (!function_exists('register_block_type')) {
            return;
        }
        wp_register_script('bpmb-block', plugins_url('assets/widget/block.js', BPMB_FILE), ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components'], Plugin::assetVersion('assets/widget/block.js'), true);
        register_block_type('bp/booking', [
            'editor_script' => 'bpmb-block',
            'attributes' => [
                'doctor' => ['type' => 'string', 'default' => ''],
                'specialty' => ['type' => 'string', 'default' => ''],
                'entry' => ['type' => 'string', 'default' => ''],
                'mode' => ['type' => 'string', 'default' => 'inline'],
                'label' => ['type' => 'string', 'default' => 'Записатися онлайн'],
            ],
            'render_callback' => fn(array $attrs) => $this->shortcode($attrs),
        ]);
    }
}
