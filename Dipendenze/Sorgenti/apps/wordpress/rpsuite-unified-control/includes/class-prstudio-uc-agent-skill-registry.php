<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Deterministic static Agent Skill registry. Workflow/capability bodies remain canonical elsewhere. */
final class PRSTUDIO_UC_Agent_Skill_Registry {
    public const VERSION = '2.0.0';
    private static ?array $cache = null;

    private static function path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'agent-skills/skill-registry.json';
    }

    private static function load(): array {
        if ( is_array( self::$cache ) ) { return self::$cache; }
        $path = self::path();
        if ( ! is_readable( $path ) ) { return self::$cache = array( 'skills'=>array(), 'counts'=>array() ); }
        $raw = (string) file_get_contents( $path );
        $doc = json_decode( $raw, true );
        if ( ! is_array( $doc ) || ! is_array( $doc['skills'] ?? null ) ) { return self::$cache = array( 'skills'=>array(), 'counts'=>array() ); }
        $doc['registry_hash'] = hash( 'sha256', $raw );
        return self::$cache = $doc;
    }

    public static function status(): array {
        $d = self::load();
        return array(
            'available'=>! empty( $d['skills'] ),
            'version'=>(string) ( $d['schema_version'] ?? self::VERSION ),
            'total'=>count( (array) ( $d['skills'] ?? array() ) ),
            'counts'=>(array) ( $d['counts'] ?? array() ),
            'registry_hash'=>(string) ( $d['registry_hash'] ?? '' ),
            'workflow_registry_hash'=>(string) ( $d['workflow_registry_hash'] ?? '' ),
            'capability_registry_hash'=>(string) ( $d['capability_registry_hash'] ?? '' ),
        );
    }

    public static function manual(array $args): array {
        $skills = (array)(self::load()['skills'] ?? array());
        if (isset($args['skill_id'])) {
            $id = (string)$args['skill_id'];
            $path = $id . '/SKILL.md';
            if (!preg_match('/\A[a-z0-9][a-z0-9_-]{0,95}\z/D', $id)) {
                return array('found'=>false, 'reason'=>'skill_not_found');
            }
            foreach ($skills as $skill) {
                if ($skill['id'] !== $id || $skill['path'] !== $path) continue;
                $file = dirname(self::path()) . '/' . $path;
                $text = is_readable($file) ? file_get_contents($file, false, null, 0, 8193) : false;
                if (is_string($text)) {
                    $text = str_replace("\r\n", "\n", $text);
                    if (strlen($text) <= 8192 && hash_equals($skill['sha256'], hash('sha256', $text))) {
                        return array('found'=>true, 'skill_id'=>$id, 'kind'=>$skill['kind'],
                            'sha256'=>$skill['sha256'], 'guidance'=>$text);
                    }
                }
                return array('found'=>false, 'reason'=>'skill_integrity_unverified');
            }
            return array('found'=>false, 'reason'=>'skill_not_found');
        }

        $query = trim(str_replace(array('-', '_'), ' ', strtolower((string)($args['skill_query'] ?? ''))));
        $terms = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY);
        $items = array();
        foreach ($skills as $skill) {
            $name = str_replace(array('-', '_'), ' ', $skill['id'] . ' ' . $skill['kind']);
            foreach ($terms as $term) {
                if (!str_contains($name, $term)) continue 2;
            }
            $items[] = array('skill_id'=>$skill['id'], 'kind'=>$skill['kind']);
        }
        $offset = max(0, (int)($args['skill_offset'] ?? 0));
        $page_size = 12;
        return array('items'=>array_slice($items, $offset, $page_size), 'total'=>count($items),
            'next_offset'=>$offset + $page_size < count($items) ? $offset + $page_size : null);
    }

    private const PRODUCT_SEO_ID = 'seo-product-reference';
    private const PRODUCT_SEO_VERSION = '1.0.0';

    public static function product_seo_work(array $command, array $auth) {
        $inputs = (array)($command['args'] ?? array());
        $action = $inputs['action'] ?? '';
        $owner = (string)($auth['client_id'] ?? '');
        if ($owner === '') return new WP_Error('seo_skill_connection_required', 'An authorized RpSuite connection is required.', array('status'=>403));
        $skill_key = 'prstudio_seo_skill_' . hash_hmac('sha256', $owner, wp_salt('auth'));
        if ($action === 'read' || $action === 'run') {
            $skill = get_option($skill_key, false);
            if (!is_array($skill)) return new WP_Error('seo_skill_not_found', 'No SEO skill is registered for this connection.', array('status'=>404));
            if ($action === 'read') return array('ok'=>true,'status'=>'completed','terminal'=>true,'skill'=>$skill);
            $result = self::product_seo_audit($inputs['product_id'] ?? null);
            if (is_wp_error($result)) return $result;
            return array('ok'=>true,'status'=>'completed','terminal'=>true,'skill_id'=>$skill['id'],
                'skill_version'=>$skill['version'],'audit'=>$result,'procedure'=>$skill['procedure']);
        }
        if (!in_array($action, array('audit','status','register'), true)) {
            return new WP_Error('seo_skill_action_invalid', 'Use audit, status, register, read or run.', array('status'=>400));
        }
        if (PRSTUDIO_UC_Execution_Guard::simulation($command)) {
            return array('ok'=>true,'status'=>'planned','terminal'=>true,'executed'=>false,'action'=>$action);
        }
        $request_id = $inputs['request_id'] ?? ($action === 'audit' ? 'seo_' . wp_generate_uuid4() : '');
        if (!is_string($request_id) || !preg_match('/\A[A-Za-z0-9_.:-]{8,128}\z/D', $request_id)) {
            return new WP_Error('seo_skill_request_id_required', 'Supply the original SEO audit request_id.', array('status'=>400));
        }
        $audit_key = 'prstudio_seo_audit_' . hash_hmac('sha256', $request_id, $skill_key);
        if ($action === 'audit') {
            $audit = self::product_seo_audit($inputs['product_id'] ?? null);
            if (is_wp_error($audit)) return $audit;
            $checkpoint = array('product_id'=>$audit['product_id'],'reference'=>$audit['state_sha256']);
            add_option($audit_key, $checkpoint, '', false);
            if (get_option($audit_key, false) !== $checkpoint) {
                return new WP_Error('seo_skill_checkpoint_conflict', 'The original audit identity differs or could not be saved.', array('status'=>409));
            }
            $receipt = self::product_seo_checkpoint($request_id, $checkpoint, get_option($skill_key, false));
            if (empty($inputs['compact'])) $receipt['audit'] = $audit;
            if ($receipt['registration_available']) {
                $receipt['next_step'] = array('operation'=>'seo.product.skill','args'=>array('action'=>'register','request_id'=>$request_id));
            }
            return $receipt;
        }
        if ($action === 'status') {
            $checkpoint = get_option($audit_key, false);
            if (!is_array($checkpoint)) return new WP_Error('seo_skill_audit_not_found',
                'No saved reference audit matches this request and connection.', array('status'=>404));
            return self::product_seo_checkpoint($request_id, $checkpoint, get_option($skill_key, false));
        }

        $permission = PRSTUDIO_UC_Execution_Guard::assert_write($command);
        if (is_wp_error($permission)) return $permission;
        $saved_skill = get_option($skill_key, false);
        if (is_array($saved_skill) && ($saved_skill['source_request_id'] ?? '') === $request_id) {
            return array('ok'=>true,'status'=>'completed','terminal'=>true,'skill'=>$saved_skill,'idempotent_replay'=>true);
        }
        $checkpoint = get_option($audit_key, false);
        if (!is_array($checkpoint)) return new WP_Error('seo_skill_audit_not_found', 'No saved reference audit matches this request and connection.', array('status'=>404));
        $audit = self::product_seo_audit($checkpoint['product_id']);
        if (is_wp_error($audit)) return $audit;
        if ($audit['state_sha256'] !== $checkpoint['reference']) {
            return new WP_Error('seo_skill_reference_changed', 'The reference changed after the audit. Start a new reference audit.', array('status'=>409));
        }
        $skill = array('id'=>self::PRODUCT_SEO_ID,'version'=>self::PRODUCT_SEO_VERSION,
            'source_request_id'=>$request_id,'reference_product_id'=>$checkpoint['product_id'],
            'reference_sha256'=>$checkpoint['reference'],'procedure'=>array(
                array('phase'=>'audit','operation'=>'seo.product.skill','action'=>'run'),
                array('phase'=>'review_original_media','operation'=>'media.image.read','variant'=>'original'),
                array('phase'=>'research_keywords','source'=>'Google Trends','requires_browser_evidence'=>true),
                array('phase'=>'draft','fields'=>array('commercial_title','short_description','description','slug',
                    'rank_math_title','rank_math_description','rank_math_focus_keyword','media_alt','media_title','media_caption','media_description')),
                array('phase'=>'apply_and_read_back','workflow_id'=>'commerce_product_seo','requires_write_scope'=>true),
            ),'product_effect'=>'read_only');
        add_option($skill_key, $skill, '', false);
        if (get_option($skill_key, false) !== $skill) {
            return new WP_Error('seo_skill_registration_conflict', 'This connection already has a different SEO skill registration or the write could not be verified.', array('status'=>409));
        }
        return array('ok'=>true,'status'=>'completed','terminal'=>true,'workflow_state'=>'skill_registered','skill'=>$skill,
            'executed'=>true,'mutated'=>true,'verified'=>true,
            'readback'=>array('skill_id'=>$skill['id'],'version'=>$skill['version'],'source_request_id'=>$request_id));
    }

    private static function product_seo_checkpoint(string $request_id, array $checkpoint, $saved_skill): array {
        $registered = is_array($saved_skill) && ($saved_skill['source_request_id'] ?? '') === $request_id;
        $receipt = array(
            'ok'=>true,'status'=>'completed','terminal'=>true,'request_id'=>$request_id,
            'workflow_state'=>$registered ? 'skill_registered' : 'reference_audited',
            'reference_product_id'=>$checkpoint['product_id'],'reference_sha256'=>$checkpoint['reference'],
            'registration_available'=>!is_array($saved_skill),
            'handoff'=>array(
                'prompt'=>'@RpSuite controlla in sola lettura lo stato del lavoro SEO ' . $request_id . '.',
                'tool'=>'prstudio_command',
                'arguments'=>array('operation'=>'seo.product.skill','read_only'=>true,
                    'args'=>array('action'=>'status','request_id'=>$request_id)),
            ),
        );
        if ($registered) {
            $receipt['skill_id'] = $saved_skill['id'];
            $receipt['skill_version'] = $saved_skill['version'];
        }
        return $receipt;
    }

    private static function product_seo_audit($id) {
        if (!is_int($id) || $id < 1) return new WP_Error('seo_skill_product_id_required', 'Supply a positive WooCommerce product_id.', array('status'=>400));
        $product = PRSTUDIO_UC_Commerce_Engine::product_read(array('id'=>$id));
        if (is_wp_error($product)) return $product;
        $wc = wc_get_product($id);
        if (!$wc) return new WP_Error('seo_skill_reference_missing', 'The reference product is unavailable.', array('status'=>404));
        $ids = array_values(array_unique(array_filter(array_merge(array((int)$wc->get_image_id()), $wc->get_gallery_image_ids()))));
        $media = array();
        foreach (array_slice($ids, 0, 100) as $attachment_id) {
            $attachment = get_post($attachment_id);
            $original = wp_get_original_image_path($attachment_id);
            $media[] = array('id'=>$attachment_id,'original_available'=>is_string($original) && is_file($original),
                'alt'=>(string)get_post_meta($attachment_id,'_wp_attachment_image_alt',true),
                'title'=>(string)($attachment->post_title ?? ''),'caption'=>(string)($attachment->post_excerpt ?? ''),
                'description'=>(string)($attachment->post_content ?? ''));
        }
        $rank_math = (array)($product['seo'] ?? array());
        $snapshot = array('product_id'=>$id,'title'=>(string)$wc->get_name(),'slug'=>(string)$wc->get_slug(),
            'short_description_bytes'=>strlen($wc->get_short_description()),'description_bytes'=>strlen($wc->get_description()),
            'rank_math'=>$rank_math,'rank_math_active'=>defined('RANK_MATH_VERSION'),
            'media'=>$media,'media_total'=>count($ids),'media_metadata_complete'=>count($ids)===count($media),
            'original_pixels_reviewed'=>false,'keyword_research_verified'=>false,'product_effect'=>'read_only');
        $snapshot['state_sha256'] = hash('sha256', wp_json_encode(array($product['state_sha256'], $snapshot)));
        return $snapshot;
    }

    private static function tokens( string $value ): array {
        return array_values( array_unique( array_filter( preg_split( '/[^a-z0-9]+/', strtolower( $value ) ) ?: array(), static fn( $x ) => strlen( $x ) >= 2 ) ) );
    }

    public static function search( string $query, int $limit = 12 ): array {
        $q = self::tokens( $query ); $rows = array();
        foreach ( (array) ( self::load()['skills'] ?? array() ) as $skill ) {
            if ( ! is_array( $skill ) ) { continue; }
            $hay = self::tokens( implode( ' ', array( (string) ( $skill['id'] ?? '' ), (string) ( $skill['kind'] ?? '' ), (string) ( $skill['domain'] ?? '' ) ) ) );
            $score = 0;
            foreach ( $q as $token ) { foreach ( $hay as $h ) { if ( $h === $token ) { $score += 10; break; } if ( strlen( $token ) >= 4 && ( str_starts_with( $h, $token ) || str_starts_with( $token, $h ) ) ) { $score += 2; break; } } }
            if ( $score > 0 ) { $rows[] = array( 'score'=>$score ) + $skill; }
        }
        usort( $rows, static fn( $a, $b ) => (int) $b['score'] <=> (int) $a['score'] ?: strcmp( (string) $a['id'], (string) $b['id'] ) );
        return array( 'query'=>$query, 'items'=>array_slice( $rows, 0, max( 1, min( 50, $limit ) ) ), 'registry_hash'=>(string) ( self::load()['registry_hash'] ?? '' ) );
    }

    public static function domain( string $domain ): ?array {
        $domain = sanitize_key( $domain );
        foreach ( (array) ( self::load()['skills'] ?? array() ) as $skill ) {
            if ( 'domain' === (string) ( $skill['kind'] ?? '' ) && $domain === sanitize_key( (string) ( $skill['domain'] ?? '' ) ) ) { return $skill; }
        }
        return null;
    }
}
