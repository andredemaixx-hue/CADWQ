<?php
/**
 * Awin Provider Class
 * Implements Awin API, parsing data, mapping to CPT
 */

namespace CouponImporter\Providers;

if (!defined('ABSPATH')) {
    exit;
}

class Awin {

    private $api_base_url = 'https://api.awin.com';
    private $logger;

    public function __construct() {
        $this->logger = new \CouponImporter\Logger();
    }

    public function get_name() {
        return __('Awin', '7k-coupons-importer');
    }

    public function get_settings_fields() {
        return array(
            'api_token' => array(
                'label' => __('API Token', '7k-coupons-importer'),
                'type' => 'password',
                'required' => true,
                'description' => __('Token de autenticação da API Awin', '7k-coupons-importer')
            ),
            'publisher_id' => array(
                'label' => __('Publisher ID', '7k-coupons-importer'),
                'type' => 'text',
                'required' => true,
                'description' => __('Seu Publisher ID da Awin (necessário para buscar categorias)', '7k-coupons-importer')
            ),
            'import_limit' => array(
                'label' => __('Limite de Importação', '7k-coupons-importer'),
                'type' => 'number',
                'default' => 50,
                'description' => __('Número máximo de cupons por importação', '7k-coupons-importer')
            ),
            'enable_cron' => array(
                'label' => __('Importação Automática', '7k-coupons-importer'),
                'type' => 'checkbox',
                'default' => 0,
                'description' => __('Ativar importação automática via cron', '7k-coupons-importer')
            ),
            'cron_schedule' => array(
                'label' => __('Frequência', '7k-coupons-importer'),
                'type' => 'select',
                'default' => 'daily',
                'options' => array(
                    'hourly' => __('A cada hora', '7k-coupons-importer'),
                    'twicedaily' => __('Duas vezes ao dia', '7k-coupons-importer'),
                    'daily' => __('Diariamente', '7k-coupons-importer')
                ),
                'description' => __('Com que frequência executar a importação automática', '7k-coupons-importer')
            )
        );
    }

    public function validate_settings($settings) {
        if (empty($settings['api_token'])) {
            return false;
        }

        if (empty($settings['publisher_id'])) {
            return false;
        }

        return true;
    }

    public function test_connection($settings) {
        try {
            $endpoint = '/publishers/' . $settings['publisher_id'] . '/programmes';
            $params = array(
                'relationship' => 'joined'
            );
            $response = $this->make_api_request($endpoint, $settings, $params);

            if (is_wp_error($response)) {
                $this->logger->log('error', 'Awin test connection failed: ' . $response->get_error_message());
                return false;
            }

            return true;
        } catch (Exception $e) {
            $this->logger->log('error', 'Awin test connection exception: ' . $e->getMessage());
            return false;
        }
    }

    public function get_coupons($settings, $limit = null) {
        $limit = $limit ?: (isset($settings['import_limit']) ? intval($settings['import_limit']) : 50);
        $all_promotions = array();

        $this->logger->log('info', sprintf('Awin: Iniciando busca de cupons, limite: %d', $limit));

        // Correct endpoint according to Awin API documentation
        $endpoint = '/publisher/' . $settings['publisher_id'] . '/promotions';

        // Build filters from settings
        $filters = array(
            'membership' => isset($settings['filter_membership']) ? $settings['filter_membership'] : 'joined',
            'status' => isset($settings['filter_status']) ? $settings['filter_status'] : 'active',
            'type' => isset($settings['filter_type']) ? $settings['filter_type'] : 'all'
        );

        // Add exclusive filter if enabled
        if (isset($settings['filter_exclusive_only']) && $settings['filter_exclusive_only']) {
            $filters['exclusiveOnly'] = true;
        }

        // Add advertiser IDs if specified
        if (!empty($settings['filter_advertiser_ids'])) {
            $advertiser_ids = array_map('intval', array_map('trim', explode(',', $settings['filter_advertiser_ids'])));
            $filters['advertiserIds'] = array_filter($advertiser_ids);
        }

        // Add region codes if specified
        if (!empty($settings['filter_region_codes'])) {
            $region_codes = array_map('trim', array_map('strtoupper', explode(',', $settings['filter_region_codes'])));
            $filters['regionCodes'] = array_filter($region_codes);
        }

        // Build request body according to API documentation
        $body = array(
            'filters' => $filters,
            'pagination' => array(
                'page' => 1,
                'pageSize' => min(200, $limit)
            )
        );

        $this->logger->log('debug', 'Awin: Filtros aplicados: ' . json_encode($filters));

        $response = $this->make_api_post_request($endpoint, $settings, $body);

        if (is_wp_error($response)) {
            $this->logger->log('error', 'Awin API error: ' . $response->get_error_message());
            throw new \Exception($response->get_error_message());
        }

        // Log the raw response structure for debugging
        $this->logger->log('debug', 'Awin API Response structure: ' . print_r(array_keys($response), true));

        // The API returns promotions in 'data' key
        $promotions_data = array();
        
        if (isset($response['data']) && is_array($response['data'])) {
            $promotions_data = $response['data'];
        } elseif (isset($response['promotions']) && is_array($response['promotions'])) {
            $promotions_data = $response['promotions'];
        } elseif (isset($response['items']) && is_array($response['items'])) {
            $promotions_data = $response['items'];
        } elseif (is_array($response) && !empty($response)) {
            // If response is directly an array of promotions
            $promotions_data = $response;
        }

        $this->logger->log('info', sprintf('Awin: %d promoções encontradas na API', count($promotions_data)));

        if (empty($promotions_data)) {
            $response_keys = is_array($response) ? implode(', ', array_keys($response)) : 'N/A';
            $this->logger->log('warning', 'Awin: Nenhuma promoção encontrada. Response keys: ' . $response_keys);
            return array();
        }

        $all_promotions = $this->parse_coupons($promotions_data);

        if (count($all_promotions) > $limit) {
            $all_promotions = array_slice($all_promotions, 0, $limit);
        }

        $this->logger->log('info', sprintf('Awin: %d cupons processados com sucesso', count($all_promotions)));

        return $all_promotions;
    }

    private function make_api_request($endpoint, $settings, $params = array()) {
        $start_time = microtime(true);

        $url = $this->api_base_url . $endpoint;

        if (!empty($params)) {
            $url = add_query_arg($params, $url);
        }

        $args = array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . trim($settings['api_token']),
                'User-Agent' => 'WordPress/7K-Coupons-Importer',
                'Accept' => 'application/json'
            )
        );

        $this->logger->log('debug', sprintf('Awin API Request: %s', $url));

        $response = wp_remote_get($url, $args);
        $response_time = (microtime(true) - $start_time) * 1000;

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->logger->log_api_request('awin', $endpoint, 0, $response_time, $error_msg);
            $this->logger->log('error', sprintf('Awin request error: %s', $error_msg));
            return $response;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        $this->logger->log_api_request('awin', $endpoint, $response_code, $response_time);

        if ($response_code !== 200) {
            $error_message = sprintf('API returned status code: %d. Response: %s', $response_code, substr($body, 0, 500));
            $this->logger->log('error', 'Awin API Error: ' . $error_message);
            return new \WP_Error('api_error', $error_message);
        }

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->log('error', 'Awin JSON decode error: ' . json_last_error_msg());
            return new \WP_Error('json_error', 'Invalid JSON response: ' . json_last_error_msg());
        }

        return $data;
    }

    private function make_api_post_request($endpoint, $settings, $body = array()) {
        $start_time = microtime(true);

        $url = $this->api_base_url . $endpoint;

        $args = array(
            'timeout' => 30,
            'method' => 'POST',
            'headers' => array(
                'Authorization' => 'Bearer ' . trim($settings['api_token']),
                'User-Agent' => 'WordPress/7K-Coupons-Importer',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($body)
        );

        $this->logger->log('debug', sprintf('Awin API POST Request: %s | Body: %s', $url, json_encode($body)));

        $response = wp_remote_post($url, $args);
        $response_time = (microtime(true) - $start_time) * 1000;

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->logger->log_api_request('awin', $endpoint, 0, $response_time, $error_msg);
            $this->logger->log('error', sprintf('Awin request error: %s', $error_msg));
            return $response;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body_response = wp_remote_retrieve_body($response);

        // Log completo da resposta para debug
        $this->logger->log('debug', sprintf('Awin API Response Code: %d', $response_code));
        $this->logger->log('debug', sprintf('Awin API Response Body (first 2000 chars): %s', substr($body_response, 0, 2000)));

        $this->logger->log_api_request('awin', $endpoint, $response_code, $response_time);

        if ($response_code !== 200) {
            $error_message = sprintf('API returned status code: %d. Response: %s', $response_code, substr($body_response, 0, 500));
            $this->logger->log('error', 'Awin API Error: ' . $error_message);
            return new \WP_Error('api_error', $error_message);
        }

        $data = json_decode($body_response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->log('error', 'Awin JSON decode error: ' . json_last_error_msg());
            return new \WP_Error('json_error', 'Invalid JSON response: ' . json_last_error_msg());
        }

        // Log da estrutura decodificada
        $this->logger->log('debug', 'Awin API Response decoded keys: ' . implode(', ', array_keys($data)));
        if (isset($data['promotions'])) {
            $this->logger->log('debug', sprintf('Awin API: Found %d promotions in response', count($data['promotions'])));
        }

        return $data;
    }

    private function parse_coupons($api_coupons) {
        $parsed_coupons = array();

        if (!is_array($api_coupons)) {
            $this->logger->log('error', 'Awin parse_coupons: Expected array, got ' . gettype($api_coupons));
            return $parsed_coupons;
        }

        $this->logger->log('debug', sprintf('Awin: Parsing %d coupons', count($api_coupons)));

        foreach ($api_coupons as $index => $api_coupon) {
            if (!is_array($api_coupon)) {
                $this->logger->log('warning', sprintf('Awin: Coupon at index %d is not an array', $index));
                continue;
            }

            $parsed_coupon = $this->parse_single_coupon($api_coupon);
            if ($parsed_coupon) {
                $parsed_coupons[] = $parsed_coupon;
            } else {
                $this->logger->log('debug', sprintf('Awin: Coupon at index %d failed validation (title: %s)', 
                    $index, 
                    isset($api_coupon['title']) ? substr($api_coupon['title'], 0, 50) : 'N/A'
                ));
            }
        }

        $this->logger->log('info', sprintf('Awin: Successfully parsed %d out of %d coupons', 
            count($parsed_coupons), 
            count($api_coupons)
        ));

        return $parsed_coupons;
    }

    private function parse_single_coupon($api_coupon) {
        $coupon = array();

        // Log para debug
        if (!isset($api_coupon['title']) || empty($api_coupon['title'])) {
            $this->logger->log('debug', 'Awin: Coupon sem título. Keys: ' . implode(', ', array_keys($api_coupon)));
        }

        $coupon['title'] = isset($api_coupon['title']) ? sanitize_text_field($api_coupon['title']) : '';
        $coupon['description'] = $this->build_description($api_coupon);
        
        // Use urlTracking if available, otherwise use url
        $coupon['link'] = isset($api_coupon['urlTracking']) ? esc_url_raw($api_coupon['urlTracking']) : 
                         (isset($api_coupon['url']) ? esc_url_raw($api_coupon['url']) : '');

        // Extract voucher code from voucher object
        $coupon['code'] = '';
        if (isset($api_coupon['voucher']['code'])) {
            $coupon['code'] = sanitize_text_field($api_coupon['voucher']['code']);
        }

        $coupon['advertiser'] = '';
        $coupon['advertiser_id'] = '';
        if (isset($api_coupon['advertiser']['name'])) {
            $coupon['advertiser'] = sanitize_text_field($api_coupon['advertiser']['name']);
        }
        if (isset($api_coupon['advertiser']['id'])) {
            $coupon['advertiser_id'] = intval($api_coupon['advertiser']['id']);
        }

        $coupon['start_date'] = '';
        if (isset($api_coupon['startDate'])) {
            $coupon['start_date'] = coupon_importer_parse_date($api_coupon['startDate']);
        }
        $coupon['expiration'] = '';
        if (isset($api_coupon['endDate'])) {
            $coupon['expiration'] = coupon_importer_parse_date($api_coupon['endDate']);
        }

        $coupon['discount'] = $this->extract_discount($api_coupon);

        $coupon['promotion_type'] = isset($api_coupon['type']) ? sanitize_text_field($api_coupon['type']) : '';

        $coupon['tags'] = array();
        $coupon['category'] = array();

        // A Awin não retorna categorias específicas na API de promoções
        // Vamos usar o nome do anunciante como categoria principal
        if (!empty($coupon['advertiser'])) {
            $coupon['category'][] = $coupon['advertiser'];
        }

        // Adicionar tipo de promoção como categoria também
        if (!empty($coupon['promotion_type'])) {
            $type_label = $coupon['promotion_type'] === 'voucher' ? 'Cupons' : 'Promoções';
            $coupon['category'][] = $type_label;
        }

        // Add regions as tags (not categories)
        if (isset($api_coupon['regions']['list']) && is_array($api_coupon['regions']['list'])) {
            foreach ($api_coupon['regions']['list'] as $region) {
                if (isset($region['name'])) {
                    $region_name = sanitize_text_field($region['name']);
                    $coupon['tags'][] = $region_name;
                }
            }
        }

        $coupon['coupon_type'] = $this->determine_coupon_type($api_coupon);

        // Log para debug do tipo do cupom
        $this->logger->log('debug', sprintf('Awin: Cupom "%s" - Type: %s, Has Code: %s, Coupon Type: %d',
            substr($coupon['title'], 0, 50),
            isset($api_coupon['type']) ? $api_coupon['type'] : 'N/A',
            !empty($coupon['code']) ? 'Yes' : 'No',
            $coupon['coupon_type']
        ));

        // Check if voucher is exclusive
        $coupon['is_exclusive'] = 0;
        if (isset($api_coupon['voucher']['exclusive']) && $api_coupon['voucher']['exclusive']) {
            $coupon['is_exclusive'] = 1;
        }
        
        $coupon['deeplink'] = $coupon['link'];

        // Use promotionId as external_id
        $coupon['external_id'] = $this->generate_external_id($api_coupon);

        if ($coupon['is_exclusive'] && !in_array('exclusive', $coupon['tags'])) {
            $coupon['tags'][] = 'exclusive';
        }

        if (!empty($coupon['code'])) {
            $coupon['tags'][] = 'cupom';
        } else {
            $coupon['tags'][] = 'oferta';
        }

        // Validação: título e link são obrigatórios
        if (empty($coupon['title'])) {
            $this->logger->log('warning', 'Awin: Cupom rejeitado - título vazio. ID: ' . ($api_coupon['promotionId'] ?? 'N/A'));
            return null;
        }
        
        if (empty($coupon['link'])) {
            $this->logger->log('warning', 'Awin: Cupom rejeitado - link vazio. Título: ' . substr($coupon['title'], 0, 50));
            return null;
        }

        return $coupon;
    }

    private function generate_external_id($api_coupon) {
        // Use promotionId as the primary identifier
        if (isset($api_coupon['promotionId'])) {
            return 'awin_' . $api_coupon['promotionId'];
        }

        if (isset($api_coupon['id'])) {
            return 'awin_' . $api_coupon['id'];
        }

        $advertiser_id = isset($api_coupon['advertiser']['id']) ? $api_coupon['advertiser']['id'] : '';
        $title = isset($api_coupon['title']) ? $api_coupon['title'] : '';

        if (!empty($advertiser_id) && !empty($title)) {
            return 'awin_' . $advertiser_id . '_' . substr(md5($title), 0, 8);
        }

        return 'awin_' . md5(serialize($api_coupon));
    }

    private function build_description($api_coupon) {
        $description_parts = array();

        if (isset($api_coupon['description']) && !empty($api_coupon['description'])) {
            $description_parts[] = sanitize_textarea_field($api_coupon['description']);
        }

        if (isset($api_coupon['terms']) && !empty($api_coupon['terms']) && $api_coupon['terms'] !== '...') {
            $description_parts[] = "Termos: " . sanitize_textarea_field($api_coupon['terms']);
        }

        if (isset($api_coupon['restrictions']) && !empty($api_coupon['restrictions'])) {
            $description_parts[] = "Restrições: " . sanitize_textarea_field($api_coupon['restrictions']);
        }

        return !empty($description_parts) ? implode("\n\n", $description_parts) : '';
    }

    private function extract_discount($api_coupon) {
        if (!empty($api_coupon['discount'])) {
            return $api_coupon['discount'];
        }

        if (!empty($api_coupon['discountAmount'])) {
            return $api_coupon['discountAmount'];
        }

        if (!empty($api_coupon['discountPercentage'])) {
            return $api_coupon['discountPercentage'] . '% OFF';
        }

        $text = ($api_coupon['title'] ?? '') . ' ' . ($api_coupon['description'] ?? '');

        if (preg_match('/(\d+)%\s*(off|desconto|discount)/i', $text, $matches)) {
            return $matches[1] . '% OFF';
        }

        if (preg_match('/£(\d+(?:\.\d{2})?)\s*(off|desconto|discount)/i', $text, $matches)) {
            return '£' . $matches[1] . ' OFF';
        }

        if (preg_match('/\$(\d+(?:\.\d{2})?)\s*(off|desconto|discount)/i', $text, $matches)) {
            return '$' . $matches[1] . ' OFF';
        }

        return '';
    }

    private function determine_coupon_type($api_coupon) {
        // Verificar se tem código de voucher
        if (isset($api_coupon['voucher']['code']) && !empty($api_coupon['voucher']['code'])) {
            return 1; // Cupom com código
        }

        // Verificar pelo tipo da promoção
        if (isset($api_coupon['type']) && $api_coupon['type'] === 'voucher') {
            return 1; // É voucher/cupom
        }

        return 3; // Oferta/deal
    }

    private function is_exclusive_offer($api_coupon) {
        if (isset($api_coupon['exclusive']) && $api_coupon['exclusive']) {
            return 1;
        }

        $exclusive_indicators = array('exclusive', 'exclusivo', 'especial', 'vip', 'limited');

        $text_to_check = strtolower(
            ($api_coupon['title'] ?? '') . ' ' .
            ($api_coupon['description'] ?? '') . ' ' .
            ($api_coupon['type'] ?? '')
        );

        foreach ($exclusive_indicators as $indicator) {
            if (strpos($text_to_check, $indicator) !== false) {
                return 1;
            }
        }

        return 0;
    }

    public function get_advertisers($settings) {
        $endpoint = '/publishers/' . $settings['publisher_id'] . '/programmes';
        $params = array(
            'relationship' => 'joined'
        );

        $response = $this->make_api_request($endpoint, $settings, $params);

        if (is_wp_error($response)) {
            $this->logger->log('error', 'Awin get_advertisers error: ' . $response->get_error_message());
            return array();
        }

        $programmes = isset($response['programmes']) ? $response['programmes'] : (is_array($response) ? $response : array());

        if (!is_array($programmes)) {
            return array();
        }

        $advertisers = array();
        foreach ($programmes as $programme) {
            if (isset($programme['advertiserId']) && isset($programme['advertiserName'])) {
                $advertisers[] = array(
                    'id' => $programme['advertiserId'],
                    'name' => $programme['advertiserName']
                );
            }
        }

        return $advertisers;
    }

    public function get_categories($settings) {
        return array(
            array('id' => 'fashion', 'name' => 'Fashion'),
            array('id' => 'electronics', 'name' => 'Electronics'),
            array('id' => 'home', 'name' => 'Home & Garden'),
            array('id' => 'travel', 'name' => 'Travel'),
            array('id' => 'health', 'name' => 'Health & Beauty'),
            array('id' => 'sports', 'name' => 'Sports & Outdoors'),
            array('id' => 'books', 'name' => 'Books & Media'),
            array('id' => 'food', 'name' => 'Food & Drink'),
        );
    }

    public function get_commission_groups($settings) {
        $endpoint = '/' . $settings['publisher_id'] . '/commissiongroups';
        $response = $this->make_api_request($endpoint, $settings);

        if (is_wp_error($response)) {
            return array();
        }

        return isset($response['commissionGroups']) ? $response['commissionGroups'] : array();
    }

    /**
     * Busca a categoria do anunciante via API e cria taxonomia awin_category
     */
    private function get_advertiser_category($advertiser_id, $settings) {
        if (empty($advertiser_id)) {
            return null;
        }

        // Verificar cache local
        $cache_key = 'awin_advertiser_' . $advertiser_id;
        $cached_category = get_transient($cache_key);
        
        if ($cached_category !== false) {
            return $cached_category;
        }

        // Buscar via API
        $publisher_id = isset($settings['publisher_id']) ? $settings['publisher_id'] : '';
        if (empty($publisher_id)) {
            return null;
        }

        $url = sprintf(
            'https://api.awin.com/publishers/%s/programmedetails?advertiserId=%s',
            $publisher_id,
            $advertiser_id
        );

        $response = wp_remote_get($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $settings['api_token']
            ),
            'timeout' => 15
        ));

        if (is_wp_error($response)) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        $primary_sector = null;
        if (isset($data['primarySector'])) {
            $primary_sector = $data['primarySector'];
        } elseif (isset($data[0]['primarySector'])) {
            $primary_sector = $data[0]['primarySector'];
        }

        if (empty($primary_sector)) {
            return null;
        }

        // Criar ou obter termo da taxonomia awin_category
        $term = $this->create_or_get_awin_category($primary_sector);
        
        // Cachear por 7 dias
        set_transient($cache_key, $term, 7 * DAY_IN_SECONDS);

        return $term;
    }

    /**
     * Cria ou obtém termo da taxonomia awin_category
     */
    private function create_or_get_awin_category($category_name) {
        // Registrar taxonomia se ainda não existir
        if (!taxonomy_exists('awin_category')) {
            register_taxonomy('awin_category', 'imported_coupon', array(
                'label' => __('Categorias Awin', '7k-coupons-importer'),
                'public' => false,
                'show_ui' => true,
                'show_in_menu' => false,
                'hierarchical' => true,
                'rewrite' => false
            ));
        }

        // Verificar se termo já existe
        $term = term_exists($category_name, 'awin_category');
        
        if (!$term) {
            $term = wp_insert_term($category_name, 'awin_category');
            if (is_wp_error($term)) {
                return null;
            }
        }

        return $category_name;
    }

    private function map_promotion_type($type) {
        $type_map = array(
            'voucher' => 'Cupom',
            'deal' => 'Oferta',
            'promotion' => 'Promoção'
        );
        
        return isset($type_map[$type]) ? $type_map[$type] : 'Oferta';
    }
}