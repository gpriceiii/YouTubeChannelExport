<?php
/**
 * Plugin Name: YouTube Channel Importer
 * Plugin URI: https://wp-tutoring.com
 * Description: Imports YouTube videos and shorts from a channel into a custom post type
 * Version: 1.0.0
 * Author: Grant J. Price III - ByRivers Tech LLc
 * License: GPL v2 or later
 */

if (!defined('ABSPATH')) {
    exit;
}

class YouTube_Channel_Importer {
    
    private $api_key;
    private $channel_id;
    
    public function __construct() {
        add_action('init', array($this, 'register_cpt'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('wp_ajax_import_youtube_videos', array($this, 'ajax_import_videos'));
    }
    
    public function register_cpt() {
        $labels = array(
            'name' => 'YouTube Videos',
            'singular_name' => 'YouTube Video',
            'add_new' => 'Add New',
            'add_new_item' => 'Add New YouTube Video',
            'edit_item' => 'Edit YouTube Video',
            'new_item' => 'New YouTube Video',
            'view_item' => 'View YouTube Video',
            'search_items' => 'Search YouTube Videos',
            'not_found' => 'No YouTube videos found',
            'not_found_in_trash' => 'No YouTube videos found in trash'
        );
        
        $args = array(
            'labels' => $labels,
            'public' => true,
            'has_archive' => true,
            'publicly_queryable' => true,
            'show_ui' => true,
            'show_in_menu' => true,
            'show_in_rest' => true,
            'supports' => array('title', 'editor', 'thumbnail', 'custom-fields'),
            'menu_icon' => 'dashicons-video-alt3',
            'rewrite' => array('slug' => 'youtube')
        );
        
        register_post_type('youtube', $args);
    }
    
    public function add_admin_menu() {
        add_submenu_page(
            'edit.php?post_type=youtube',
            'Import Settings',
            'Import Settings',
            'manage_options',
            'youtube-importer',
            array($this, 'settings_page')
        );
    }
    
    public function register_settings() {
        register_setting('youtube_importer_settings', 'youtube_api_key');
        register_setting('youtube_importer_settings', 'youtube_channel_id');
    }
    
    public function settings_page() {
        ?>
        <div class="wrap">
            <h1>YouTube Channel Importer Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('youtube_importer_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="youtube_api_key">YouTube API Key</label>
                        </th>
                        <td>
                            <input type="text" 
                                   id="youtube_api_key" 
                                   name="youtube_api_key" 
                                   value="<?php echo esc_attr(get_option('youtube_api_key')); ?>" 
                                   class="regular-text" />
                            <p class="description">Get your API key from <a href="https://console.developers.google.com" target="_blank">Google Developers Console</a></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="youtube_channel_id">YouTube Channel ID</label>
                        </th>
                        <td>
                            <input type="text" 
                                   id="youtube_channel_id" 
                                   name="youtube_channel_id" 
                                   value="<?php echo esc_attr(get_option('youtube_channel_id')); ?>" 
                                   class="regular-text" />
                            <p class="description">Enter the YouTube channel ID (e.g., UCxxxxxxxxxxxxxx)</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
            
            <hr>
            
            <h2>Import Videos</h2>
            <p>Click the button below to import videos and shorts from your YouTube channel.</p>
            <button id="import-youtube-btn" class="button button-primary">Import Videos Now</button>
            <div id="import-status" style="margin-top: 20px;"></div>
            
            <script>
            jQuery(document).ready(function($) {
                $('#import-youtube-btn').on('click', function() {
                    var btn = $(this);
                    btn.prop('disabled', true).text('Importing...');
                    $('#import-status').html('<p>Starting import...</p>');
                    
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'import_youtube_videos'
                        },
                        success: function(response) {
                            if(response.success) {
                                $('#import-status').html('<p style="color: green;">' + response.data.message + '</p>');
                            } else {
                                $('#import-status').html('<p style="color: red;">Error: ' + response.data.message + '</p>');
                            }
                            btn.prop('disabled', false).text('Import Videos Now');
                        },
                        error: function() {
                            $('#import-status').html('<p style="color: red;">An error occurred during import.</p>');
                            btn.prop('disabled', false).text('Import Videos Now');
                        }
                    });
                });
            });
            </script>
        </div>
        <?php
    }
    
    public function ajax_import_videos() {
        check_ajax_referer('wp_ajax', false, false);
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions'));
        }
        
        $api_key = get_option('youtube_api_key');
        $channel_id = get_option('youtube_channel_id');
        
        if (empty($api_key) || empty($channel_id)) {
            wp_send_json_error(array('message' => 'Please configure API key and Channel ID first.'));
        }
        
        $videos = $this->fetch_channel_videos($api_key, $channel_id);
        
        if (is_wp_error($videos)) {
            wp_send_json_error(array('message' => $videos->get_error_message()));
        }
        
        $imported = 0;
        foreach ($videos as $video) {
            if ($this->create_youtube_post($video)) {
                $imported++;
            }
        }
        
        wp_send_json_success(array('message' => "Successfully imported {$imported} videos."));
    }
    
    private function fetch_channel_videos($api_key, $channel_id) {
        $url = "https://www.googleapis.com/youtube/v3/search?key={$api_key}&channelId={$channel_id}&part=snippet,id&order=date&maxResults=50";
        
        $response = wp_remote_get($url);
        
        if (is_wp_error($response)) {
            return $response;
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        if (isset($data['error'])) {
            return new WP_Error('api_error', $data['error']['message']);
        }
        
        if (!isset($data['items'])) {
            return new WP_Error('no_items', 'No videos found');
        }
        
        $videos = array();
        foreach ($data['items'] as $item) {
            if ($item['id']['kind'] === 'youtube#video') {
                $video_id = $item['id']['videoId'];
                $video_details = $this->fetch_video_details($api_key, $video_id);
                
                if (!is_wp_error($video_details)) {
                    $videos[] = array(
                        'video_id' => $video_id,
                        'title' => $item['snippet']['title'],
                        'description' => $item['snippet']['description'],
                        'published_at' => $item['snippet']['publishedAt'],
                        'thumbnail' => $item['snippet']['thumbnails']['high']['url'],
                        'is_short' => $this->is_short($video_details)
                    );
                }
            }
        }
        
        return $videos;
    }
    
    private function fetch_video_details($api_key, $video_id) {
        $url = "https://www.googleapis.com/youtube/v3/videos?key={$api_key}&id={$video_id}&part=contentDetails";
        
        $response = wp_remote_get($url);
        
        if (is_wp_error($response)) {
            return $response;
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        return $data;
    }
    
    private function is_short($video_details) {
        if (isset($video_details['items'][0]['contentDetails']['duration'])) {
            $duration = $video_details['items'][0]['contentDetails']['duration'];
            preg_match('/PT(\d+)M?(\d+)?S/', $duration, $matches);
            
            $minutes = isset($matches[1]) ? intval($matches[1]) : 0;
            $seconds = isset($matches[2]) ? intval($matches[2]) : 0;
            $total_seconds = ($minutes * 60) + $seconds;
            
            return $total_seconds <= 60;
        }
        
        return false;
    }
    
    private function create_youtube_post($video) {
        $existing = get_posts(array(
            'post_type' => 'youtube',
            'meta_key' => 'youtube_video_id',
            'meta_value' => $video['video_id'],
            'posts_per_page' => 1
        ));
        
        if (!empty($existing)) {
            return false;
        }
        
        $post_data = array(
            'post_title' => sanitize_text_field($video['title']),
            'post_content' => wp_kses_post($video['description']),
            'post_status' => 'publish',
            'post_type' => 'youtube',
            'post_date' => date('Y-m-d H:i:s', strtotime($video['published_at']))
        );
        
        $post_id = wp_insert_post($post_data);
        
        if ($post_id) {
            update_post_meta($post_id, 'youtube_video_id', $video['video_id']);
            update_post_meta($post_id, 'youtube_url', "https://www.youtube.com/watch?v={$video['video_id']}");
            update_post_meta($post_id, 'is_short', $video['is_short'] ? 'yes' : 'no');
            
            $this->set_featured_image($post_id, $video['thumbnail'], $video['title']);
            
            return true;
        }
        
        return false;
    }
    
    private function set_featured_image($post_id, $image_url, $title) {
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        
        $tmp = download_url($image_url);
        
        if (is_wp_error($tmp)) {
            return false;
        }
        
        $file_array = array(
            'name' => basename($image_url) . '.jpg',
            'tmp_name' => $tmp
        );
        
        $id = media_handle_sideload($file_array, $post_id, $title);
        
        if (is_wp_error($id)) {
            @unlink($file_array['tmp_name']);
            return false;
        }
        
        set_post_thumbnail($post_id, $id);
        
        return true;
    }
}

new YouTube_Channel_Importer();
