<?php
/**
 * Plugin Name: BW Empire Auto-Linker Pro
 * Description: Lightning-fast Redis internal linking engine. Features Word-Count Density & Tool Prioritization.
 * Version: 1.2.1
 * Author: BW Empire
 */

if (!defined('ABSPATH')) exit;

// ==========================================
// GITHUB AUTO-UPDATER
// ==========================================
require 'plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$myUpdateChecker = PucFactory::buildUpdateChecker(
    'https://github.com/ANXJaxx/Auto-Linking',
    __FILE__,
    'Auto-Linking'
);
// Set the branch that contains the stable release.
$myUpdateChecker->setBranch('main');

// ==========================================
// 1. ADMIN MENU & SETTINGS PAGE
// ==========================================
add_action('admin_menu', 'bw_autolinker_add_admin_menu');
add_action('admin_init', 'bw_autolinker_settings_init');

function bw_autolinker_add_admin_menu() {
    add_options_page('Auto-Linker Pro', 'Auto-Linker', 'manage_options', 'bw_autolinker', 'bw_autolinker_options_page');
}

function bw_autolinker_settings_init() {
    register_setting('bw_autolinker_pluginPage', 'bw_autolinker_settings', 'bw_autolinker_sanitize');

    add_settings_section('bw_autolinker_pluginPage_section', 'Engine Configuration', null, 'bw_autolinker_pluginPage');

    add_settings_field('enable_autolinking', 'Enable Auto-Linking', 'bw_checkbox_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'enable_autolinking', 'desc' => 'Turn the engine on or off globally.']);
    
    // 🚀 NEW: Prioritize Tools Checkbox
    add_settings_field('prioritize_tools', 'Prioritize SEO Tools', 'bw_checkbox_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'prioritize_tools', 'desc' => 'If checked, the engine will always link to an SEO Tool over a Glossary term if they compete for a phrase.']);
    
    // 🚀 NEW: Word Ratio Setting
    add_settings_field('words_per_link', 'Link Density Ratio', 'bw_number_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'words_per_link', 'default' => 200, 'desc' => 'Words required per link (e.g., 200 = 1 link every 200 words). Prevents over-optimizing short text.']);
    
    // Global Max
    add_settings_field('max_links_per_post', 'Global Max Links', 'bw_number_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'max_links_per_post', 'default' => 0, 'desc' => 'Hard limit per page load. Set to 0 to rely purely on the Density Ratio above.']);
    
    add_settings_field('target_post_types', 'Dictionary Post Types', 'bw_text_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'target_post_types', 'default' => 'seo_tool, glossary', 'desc' => 'Comma separated. E.g. seo_tool, glossary']);
    add_settings_field('target_acf_fields', 'Target ACF Fields', 'bw_text_render', 'bw_autolinker_pluginPage', 'bw_autolinker_pluginPage_section',['id' => 'target_acf_fields', 'default' => 'seo_article_content', 'desc' => 'Comma separated ACF field names.']);
}

function bw_autolinker_sanitize($input) {
    delete_transient('bw_autolink_dictionary'); // Clear Redis cache on save
    return $input;
}

// UI Render Helpers
function bw_checkbox_render($args) {
    $options = get_option('bw_autolinker_settings');
    $checked = isset($options[$args['id']]) ? checked($options[$args['id']], 1, false) : '';
    echo "<input type='checkbox' name='bw_autolinker_settings[{$args['id']}]' value='1' {$checked}> <small>{$args['desc']}</small>";
}
function bw_number_render($args) {
    $options = get_option('bw_autolinker_settings');
    $val = isset($options[$args['id']]) && $options[$args['id']] !== '' ? esc_attr($options[$args['id']]) : $args['default'];
    echo "<input type='number' name='bw_autolinker_settings[{$args['id']}]' value='{$val}' style='width: 80px;'> <small>{$args['desc']}</small>";
}
function bw_text_render($args) {
    $options = get_option('bw_autolinker_settings');
    $val = isset($options[$args['id']]) ? esc_attr($options[$args['id']]) : $args['default'];
    echo "<input type='text' name='bw_autolinker_settings[{$args['id']}]' value='{$val}' style='width: 300px;'> <small>{$args['desc']}</small>";
}

function bw_autolinker_options_page() {
    ?>
    <div class="wrap">
        <h2>🚀 SEO Empire Auto-Linker Pro</h2>
        <p>This engine automatically scans your blog posts and specific ACF fields, injecting internal links in real-time using Redis caching and strict SEO density rules.</p>
        <form action="options.php" method="post">
            <?php
            settings_fields('bw_autolinker_pluginPage');
            do_settings_sections('bw_autolinker_pluginPage');
            submit_button('Save Settings & Clear Cache');
            ?>
        </form>
    </div>
    <?php
}

// ==========================================
// 2. HOOK REGISTRATION
// ==========================================
add_action('wp', 'bw_register_autolinker_hooks');

function bw_register_autolinker_hooks() {
    $options = get_option('bw_autolinker_settings');
    
    // Abort if disabled, or not on a valid single view.
    if (empty($options['enable_autolinking']) || (!is_singular('post') && !is_page() && !is_singular('seo_tool') && !is_singular('glossary'))) {
        return;
    }

    // SAFETY CHECK: NEVER run on legal pages
    if (is_page(['privacy-policy', 'terms', 'imprint', 'terms-of-service'])) {
        return;
    }

    // Hook into standard Classic Editor content
    add_filter('the_content', 'bw_autolink_the_content', 20);

    // Hook into the specified ACF Fields dynamically
    if (!empty($options['target_acf_fields'])) {
        $acf_fields = array_map('trim', explode(',', $options['target_acf_fields']));
        foreach ($acf_fields as $acf_field) {
            if (!empty($acf_field)) {
                add_filter("acf/format_value/name={$acf_field}", 'bw_autolink_acf_content', 20, 3);
            }
        }
    }
}

function bw_autolink_the_content($content) {
    if (!is_main_query() || empty($content)) return $content;
    return bw_core_autolink_engine($content);
}

function bw_autolink_acf_content($value, $post_id, $field) {
    if (!is_string($value) || empty($value)) return $value;
    return bw_core_autolink_engine($value);
}

// ==========================================
// 3. THE CORE HIGH-PERFORMANCE ENGINE
// ==========================================
function bw_core_autolink_engine($content) {
    static $linked_terms =[];
    static $total_links_added = 0;

    $options = get_option('bw_autolinker_settings');
    
    // 🚀 NEW: Density Math Logic
    $max_global = (isset($options['max_links_per_post']) && $options['max_links_per_post'] !== '') ? intval($options['max_links_per_post']) : 0;
    $words_per_link = !empty($options['words_per_link']) ? intval($options['words_per_link']) : 200;

    // Word count for THIS specific chunk of text (ACF block or the_content)
    $word_count = str_word_count(strip_tags($content));
    
    // Calculate how many links this specific block is allowed to have
    $ratio_max = ($words_per_link > 0) ? floor($word_count / $words_per_link) : 999;
    
    if ($ratio_max <= 0) return $content; // Block is too short for even 1 link

    // Check if we already hit the global hard cap
    if ($max_global > 0 && $total_links_added >= $max_global) {
        return $content;
    }

    // FETCH DICTIONARY (From Redis Cache)
    $terms = get_transient('bw_autolink_dictionary');
    
    if (false === $terms) {
        $raw_post_types = !empty($options['target_post_types']) ? $options['target_post_types'] : 'seo_tool, glossary';
        $post_types = array_map('trim', explode(',', $raw_post_types));

        $terms = [];
        $query = new WP_Query([
            'post_type'      => $post_types,
            'posts_per_page' => -1,
            'post_status'    => 'publish',
            'fields'         => 'ids' // Ultra-light database query
        ]);
        
        if ($query->have_posts()) {
            foreach ($query->posts as $post_id) {
                $title = get_the_title($post_id);
                if (strlen($title) > 4) { // Ignore tiny words
                    $terms[] =[
                        'keyword'   => preg_quote(trim($title), '/'),
                        'url'       => get_permalink($post_id),
                        'post_type' => get_post_type($post_id) // Save post type for sorting!
                    ];
                }
            }
        }
        
        // 🚀 NEW: Advanced Priority Sorting
        $prioritize_tools = !empty($options['prioritize_tools']) ? true : false;
        
        usort($terms, function($a, $b) use ($prioritize_tools) {
            if ($prioritize_tools) {
                $a_is_tool = ($a['post_type'] === 'seo_tool') ? 1 : 0;
                $b_is_tool = ($b['post_type'] === 'seo_tool') ? 1 : 0;
                
                // If one is a tool and the other is a glossary, the tool wins!
                if ($a_is_tool !== $b_is_tool) {
                    return $b_is_tool - $a_is_tool; 
                }
            }
            // If they are the same post type, the longer phrase wins (prevents nested links)
            return strlen($b['keyword']) - strlen($a['keyword']);
        });

        set_transient('bw_autolink_dictionary', $terms, 12 * HOUR_IN_SECONDS);
    }

    if (empty($terms)) return $content;

    // THE SAFE REPLACEMENT LOGIC
    $text_nodes = preg_split('/(<[^>]*>)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
    $ignore_tags =['a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'code', 'button', 'script', 'style'];
    $inside_ignore_tag = false;
    $current_ignore_tag = '';

    $local_links_added = 0; // Tracks links added inside THIS specific content block

    foreach ($text_nodes as $index => $node) {
        
        // Stop scanning this chunk if we hit the density limit, or if we hit the global page limit
        if ($local_links_added >= $ratio_max || ($max_global > 0 && $total_links_added >= $max_global)) {
            break; 
        }

        if (strpos($node, '<') === 0) {
            if (preg_match('/^<(\w+)[^>]*>/i', $node, $matches)) {
                $tag = strtolower($matches[1]);
                if (in_array($tag, $ignore_tags)) {
                    $inside_ignore_tag = true;
                    $current_ignore_tag = $tag;
                }
            } elseif (preg_match('/^<\/(\w+)>/i', $node, $matches)) {
                $tag = strtolower($matches[1]);
                if ($tag === $current_ignore_tag) {
                    $inside_ignore_tag = false;
                    $current_ignore_tag = '';
                }
            }
            continue;
        }

        if (!$inside_ignore_tag && trim($node) !== '') {
            foreach ($terms as $term) {
                
                // Double check limits before applying a specific term
                if ($local_links_added >= $ratio_max || ($max_global > 0 && $total_links_added >= $max_global)) {
                    break;
                }

                $keyword = $term['keyword'];
                
                // Skip if this exact keyword was already linked on this page
                if (in_array($keyword, $linked_terms)) continue; 

                $pattern = '/\b(' . $keyword . ')\b/iu';

                if (preg_match($pattern, $node)) {
                    $text_nodes[$index] = preg_replace(
                        $pattern, 
                        '<a href="' . esc_url($term['url']) . '" class="bw-auto-link" style="color: var(--bw-black); text-decoration: underline; text-decoration-thickness: 1px; text-underline-offset: 4px; font-weight: 500; transition: color 0.2s ease;">$1</a>', 
                        $text_nodes[$index], 
                        1 
                    );
                    
                    array_push($linked_terms, $keyword);
                    $total_links_added++;
                    $local_links_added++;
                    $node = $text_nodes[$index]; // Update node so we don't overlap links
                    break; // Stop searching this text node, move to next paragraph
                }
            }
        }
    }

    return implode('', $text_nodes);
}