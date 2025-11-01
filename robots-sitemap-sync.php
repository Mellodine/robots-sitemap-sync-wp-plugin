<?php
/**
 * Plugin Name: Robots Sitemap Filter
 * Plugin URI: https://example.com/
 * Description: Фильтрует sitemap.xml, удаляя ссылки, запрещенные в robots.txt
 * Version: 1.0.0
 * Author: Ivan Ermolaev
 * License: GPL v2 or later
 * Text Domain: robots-sitemap-filter
 */

// Запрещаем прямой доступ
if (!defined('ABSPATH')) {
    exit;
}

class RobotsSitemapFilter {

    public function __construct() {
        add_action('init', array($this, 'init'));
    }

    public function init() {
        // Фильтр для основного sitemap
        add_filter('wp_sitemaps_posts_query_args', array($this, 'filter_posts_sitemap'), 10, 2);
        add_filter('wp_sitemaps_taxonomies_query_args', array($this, 'filter_taxonomies_sitemap'), 10, 2);
        
        // Фильтр для пользовательских sitemap
        add_filter('wp_sitemaps_add_provider', array($this, 'filter_custom_sitemap'), 10, 2);
        
        // Для плагинов SEO (Yoast, RankMath, etc.)
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', array($this, 'filter_yoast_sitemap'));
        add_filter('wpseo_sitemap_urlimages', array($this, 'filter_yoast_images'), 10, 2);
    }

    /**
     * Получает правила Disallow из robots.txt
     */
    private function get_disallow_rules() {
        $rules = array();
        $robots_file = ABSPATH . 'robots.txt';
        
        if (!file_exists($robots_file)) {
            return $rules;
        }

        $robots_content = file_get_contents($robots_file);
        $lines = explode("\n", $robots_content);
        $current_user_agent = null;

        foreach ($lines as $line) {
            $line = trim($line);
            
            // Пропускаем комментарии и пустые строки
            if (empty($line) || strpos($line, '#') === 0) {
                continue;
            }

            // Проверяем User-agent
            if (stripos($line, 'User-agent:') === 0) {
                $current_user_agent = trim(substr($line, 11));
                continue;
            }

            // Проверяем Disallow для * или всех user-agent
            if (stripos($line, 'Disallow:') === 0 && 
                in_array($current_user_agent, array('*', null))) {
                
                $path = trim(substr($line, 9));
                if (!empty($path) && $path !== '/') {
                    $rules[] = $this->pattern_to_regex($path);
                }
            }
        }

        return $rules;
    }

    /**
     * Конвертирует паттерн в regex
     */
    private function pattern_to_regex($pattern) {
        // Экранируем специальные символы, кроме *
        $regex = preg_quote($pattern, '/');
        
        // Заменяем * на .*
        $regex = str_replace('\*', '.*', $regex);
        
        // Добавляем якорь начала
        if (strpos($regex, '.*') !== 0) {
            $regex = '^' . $regex;
        }
        
        return '/' . $regex . '/';
    }

    /**
     * Проверяет, запрещен ли URL
     */
    private function is_url_disallowed($url) {
        $disallow_rules = $this->get_disallow_rules();
        
        if (empty($disallow_rules)) {
            return false;
        }

        $parsed_url = parse_url($url);
        $path = isset($parsed_url['path']) ? $parsed_url['path'] : '';

        foreach ($disallow_rules as $rule) {
            try {
                if (preg_match($rule, $path)) {
                    return true;
                }
            } catch (Exception $e) {
                // Пропускаем некорректные regex
                continue;
            }
        }

        return false;
    }

    /**
     * Фильтр для постов в sitemap
     */
    public function filter_posts_sitemap($args, $post_type) {
        if (!isset($args['post__not_in'])) {
            $args['post__not_in'] = array();
        }

        // Получаем все посты данного типа
        $all_posts = get_posts(array(
            'post_type' => $post_type,
            'posts_per_page' => -1,
            'fields' => 'ids',
            'post_status' => 'publish'
        ));

        foreach ($all_posts as $post_id) {
            $post_url = get_permalink($post_id);
            if ($this->is_url_disallowed($post_url)) {
                $args['post__not_in'][] = $post_id;
            }
        }

        return $args;
    }

    /**
     * Фильтр для таксономий в sitemap
     */
    public function filter_taxonomies_sitemap($args, $taxonomy) {
        if (!isset($args['exclude'])) {
            $args['exclude'] = array();
        }

        $terms = get_terms(array(
            'taxonomy' => $taxonomy,
            'hide_empty' => false,
            'fields' => 'ids'
        ));

        foreach ($terms as $term_id) {
            $term_url = get_term_link($term_id);
            if (!is_wp_error($term_url) && $this->is_url_disallowed($term_url)) {
                $args['exclude'][] = $term_id;
            }
        }

        return $args;
    }

    /**
     * Фильтр для пользовательских sitemap провайдеров
     */
    public function filter_custom_sitemap($provider, $name) {
        if (method_exists($provider, 'get_url_list')) {
            $url_list = $provider->get_url_list(1, $name);
            $filtered_list = array();
            
            foreach ($url_list as $url_data) {
                if (isset($url_data['loc']) && !$this->is_url_disallowed($url_data['loc'])) {
                    $filtered_list[] = $url_data;
                }
            }
            
            // Используем Reflection для установки отфильтрованного списка
            $reflection = new ReflectionClass($provider);
            $property = $reflection->getProperty('url_list');
            $property->setAccessible(true);
            $property->setValue($provider, $filtered_list);
        }
        
        return $provider;
    }

    /**
     * Фильтр для Yoast SEO
     */
    public function filter_yoast_sitemap($excluded_posts) {
        if (!is_array($excluded_posts)) {
            $excluded_posts = array();
        }

        $all_posts = get_posts(array(
            'post_type' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'post_status' => 'publish'
        ));

        foreach ($all_posts as $post_id) {
            $post_url = get_permalink($post_id);
            if ($this->is_url_disallowed($post_url)) {
                $excluded_posts[] = $post_id;
            }
        }

        return array_unique($excluded_posts);
    }

    /**
     * Фильтр для изображений в Yoast SEO
     */
    public function filter_yoast_images($images, $post_id) {
        $post_url = get_permalink($post_id);
        if ($this->is_url_disallowed($post_url)) {
            return array(); // Удаляем все изображения для запрещенных постов
        }
        return $images;
    }

    /**
     * Генерирует отфильтрованный sitemap (для ручного использования)
     */
    public function generate_filtered_sitemap() {
        if (!function_exists('wp_get_sitemaps')) {
            return false;
        }

        $sitemaps = wp_get_sitemaps();
        $filtered_urls = array();

        foreach ($sitemaps as $sitemap) {
            $url_list = $sitemap->get_url_list(1, $sitemap->name);
            
            foreach ($url_list as $url_data) {
                if (isset($url_data['loc']) && !$this->is_url_disallowed($url_data['loc'])) {
                    $filtered_urls[] = $url_data;
                }
            }
        }

        return $filtered_urls;
    }
}

// Инициализация плагина
new RobotsSitemapFilter();

// Функции для ручного использования
if (!function_exists('rsf_get_filtered_sitemap')) {
    function rsf_get_filtered_sitemap() {
        $plugin = new RobotsSitemapFilter();
        return $plugin->generate_filtered_sitemap();
    }
}

if (!function_exists('rsf_is_url_allowed')) {
    function rsf_is_url_allowed($url) {
        $plugin = new RobotsSitemapFilter();
        return !$plugin->is_url_disallowed($url);
    }
}
?>