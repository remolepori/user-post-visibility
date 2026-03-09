<?php
/**
 * Plugin Name: User Post Visibility
 * Description: Zeigt Beiträge oder CPTs nur ausgewählten Benutzern an.
 * Version: 1.0.0
 * Author: Remo Lepori
 */

if (!defined('ABSPATH')) exit;

class UPV_User_Post_Visibility {

    const META_KEY = '_upv_allowed_users';
    const OPTION_KEY = 'upv_enabled_posttypes';

    public function __construct() {
        add_action('add_meta_boxes', [$this,'add_metabox']);
        add_action('save_post', [$this,'save_metabox']);

        add_action('admin_menu', [$this,'add_settings_page']);
        add_action('admin_init', [$this,'register_settings']);

        add_action('pre_get_posts', [$this,'filter_queries']);
        add_action('template_redirect', [$this,'protect_single']);
    }

    /* ---------------------------------------------------------
     SETTINGS
    --------------------------------------------------------- */

    function add_settings_page() {
        add_options_page(
            'User Post Visibility',
            'User Post Visibility',
            'manage_options',
            'upv-settings',
            [$this,'settings_page_html']
        );
    }

    function register_settings() {
        register_setting('upv_group', self::OPTION_KEY);
    }

    function get_enabled_posttypes() {
        return (array) get_option(self::OPTION_KEY, []);
    }

    function settings_page_html() {
        $pts = get_post_types(['public'=>true],'objects');
        $enabled = $this->get_enabled_posttypes();
        ?>
        <div class="wrap">
            <h1>User Post Visibility</h1>

            <form method="post" action="options.php">
                <?php settings_fields('upv_group'); ?>

                <table class="form-table">
                    <tr>
                        <th>Aktive Post Types</th>
                        <td>
                            <?php foreach ($pts as $pt): ?>
                                <label style="display:block">
                                    <input type="checkbox"
                                           name="<?php echo self::OPTION_KEY; ?>[]"
                                           value="<?php echo esc_attr($pt->name); ?>"
                                           <?php checked(in_array($pt->name,$enabled)); ?>>
                                    <?php echo esc_html($pt->labels->singular_name); ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    /* ---------------------------------------------------------
     METABOX
    --------------------------------------------------------- */

    function add_metabox() {

        $posttypes = $this->get_enabled_posttypes();
        if (empty($posttypes)) return;

        add_meta_box(
            'upv_users',
            'Sichtbar für Benutzer',
            [$this,'metabox_html'],
            $posttypes,
            'side',
            'default'
        );
    }

    function metabox_html($post) {

        $selected = (array) get_post_meta($post->ID,self::META_KEY,true);
        $users = get_users(['orderby'=>'display_name']);

        wp_nonce_field('upv_save','upv_nonce');

        echo '<p><small>Leer lassen = sichtbar für alle</small></p>';

        echo '<div style="max-height:220px; overflow:auto;">';

        foreach ($users as $u) {
            ?>
            <label style="display:block">
                <input type="checkbox"
                       name="upv_users[]"
                       value="<?php echo esc_attr($u->ID); ?>"
                       <?php checked(in_array($u->ID,$selected)); ?>>
                <?php echo esc_html($u->display_name); ?>
            </label>
            <?php
        }

        echo '</div>';
    }

    function save_metabox($post_id) {

        if (!isset($_POST['upv_nonce'])) return;
        if (!wp_verify_nonce($_POST['upv_nonce'],'upv_save')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post',$post_id)) return;

        $users = isset($_POST['upv_users'])
            ? array_map('intval',$_POST['upv_users'])
            : [];

        if ($users) {
            update_post_meta($post_id,self::META_KEY,$users);
        } else {
            delete_post_meta($post_id,self::META_KEY);
        }
    }

    /* ---------------------------------------------------------
     FRONTEND: ARCHIVE FILTER
    --------------------------------------------------------- */

function filter_queries($query) {

    // Im Backend NICHT filtern, aber AJAX (z.B. Document Library Pro) schon
    if (is_admin() && !wp_doing_ajax()) return;

    $enabled = $this->get_enabled_posttypes();

    // Post Type der Query kann string, array oder leer sein
    $pt = $query->get('post_type');

    // Wenn ein Post Type gesetzt ist, filtern wir nur, wenn er aktiviert ist
    if (!empty($pt)) {
        if (is_array($pt)) {
            $hit = false;
            foreach ($pt as $one) {
                if (in_array($one, $enabled, true)) { $hit = true; break; }
            }
            if (!$hit) return;
        } else {
            if (!in_array($pt, $enabled, true)) return;
        }
    } else {
        // Wenn kein post_type gesetzt ist (z.B. 'any'), dann NICHT global alles filtern,
        // sondern nur auf typischen Frontend-Listen.
        // (Wenn du willst, kann man das auch noch strenger machen.)
        // Wir lassen es hier laufen, weil DLP oft den post_type setzt.
    }

    $uid = (int) get_current_user_id();

    // Sichtbarkeits-Regel:
    // - Meta fehlt => öffentlich
    // - Meta enthält User-ID => sichtbar
    // Wichtig: Array wurde als int gespeichert => serialization enthält i:123;
    $visibility_clause = [
        'relation' => 'OR',
        [
            'key'     => self::META_KEY,
            'compare' => 'NOT EXISTS',
        ],
        [
            'key'     => self::META_KEY,
            'value'   => 'i:' . $uid . ';',
            'compare' => 'LIKE',
        ],
    ];

    // Bestehende Meta-Query NICHT überschreiben (DLP braucht die ggf.)
    $existing = $query->get('meta_query');
    if (!is_array($existing)) {
        $existing = [];
    }

    // Wenn bereits Bedingungen existieren: AND-verknüpfen
    // (WordPress akzeptiert 'relation' an der Wurzel)
    if (!empty($existing)) {
        if (!isset($existing['relation'])) {
            $existing['relation'] = 'AND';
        }
        $existing[] = $visibility_clause;
        $query->set('meta_query', $existing);
    } else {
        $query->set('meta_query', [$visibility_clause]);
    }
}





    /* ---------------------------------------------------------
     FRONTEND: SINGLE
    --------------------------------------------------------- */

    function protect_single() {

        if (!is_singular()) return;

        global $post;

        $enabled = $this->get_enabled_posttypes();
        if (!in_array($post->post_type,$enabled)) return;

        $allowed = get_post_meta($post->ID,self::META_KEY,true);
        if (empty($allowed)) return;

        if (!in_array(get_current_user_id(),(array)$allowed)) {
            wp_die(
                __('Du hast keinen Zugriff auf diesen Inhalt.','upv'),
                '',
                ['response'=>404]
            );
        }
    }
}

new UPV_User_Post_Visibility();
