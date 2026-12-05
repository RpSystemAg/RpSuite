<?php
// phpcs:ignore missing_direct_file_access_protection -- direct-access guard IS present on the line below; it uses `&& ! defined('PRSTUDIO_UC_TESTING')` for testability and Plugin Check's static pattern doesn't recognize that compound form.
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
final class PRSTUDIO_UC_HTTP_Engine {
    private static function unsigned_header($value): ?int {
        if (!is_string($value) && !is_int($value)) return null;
        $text = trim((string)$value);
        if (!preg_match('/^\d+$/D', $text)) return null;
        $decimal = ltrim($text, '0');
        if ($decimal === '') return 0;
        $number = (int)$decimal;
        return (string)$number === $decimal ? $number : null;
    }

    private static function next_rest_page(string $link, string $route): ?int {
        if ($link === '' || strlen($link) > 8192) return null;
        $expected = wp_parse_url(rest_url(ltrim($route, '/')));
        if (!is_array($expected)) return null;
        parse_str((string)($expected['query'] ?? ''), $expected_query);
        preg_match_all('/<([^<>]+)>\s*((?:;[^<]*)?)/', $link, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $url, $attributes]) {
            if (!preg_match('/;\s*rel\s*=\s*(?:"([^"]*)"|([^\s;,]+))(?=\s*(?:;|,|$))/i', $attributes, $relation)) continue;
            $relations = preg_split('/\s+/', strtolower($relation[1] !== '' ? $relation[1] : ($relation[2] ?? '')));
            if (!in_array('next', $relations, true)) continue;
            $candidate = wp_parse_url($url);
            if (!is_array($candidate) || isset($candidate['user']) ||
                isset($candidate['pass']) || isset($candidate['fragment'])) continue;
            $effective_port = static fn(array $parts): int => (int)($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80));
            if (strcasecmp((string)($candidate['scheme'] ?? ''),(string)($expected['scheme'] ?? '')) !== 0 ||
                strcasecmp((string)($candidate['host'] ?? ''),(string)($expected['host'] ?? '')) !== 0 ||
                $effective_port($candidate) !== $effective_port($expected) ||
                ($candidate['path'] ?? '') !== ($expected['path'] ?? '')) continue;
            parse_str((string)($candidate['query'] ?? ''), $candidate_query);
            if (($candidate_query['rest_route'] ?? null) !== ($expected_query['rest_route'] ?? null)) continue;
            return self::unsigned_header($candidate_query['page'] ?? null);
        }
        return null;
    }

    /** Preserve only operational response metadata, never credential headers. */
    public static function rest_metadata($response, string $method, string $route, array $query): array {
        $headers = method_exists($response, 'get_headers') ? array_change_key_case($response->get_headers(), CASE_LOWER) : array();
        $status = method_exists($response, 'get_status') ? (int)$response->get_status() : 200;
        $safe = $metadata = array();
        foreach (array('x-wp-total','x-wp-totalpages') as $name) {
            $number = self::unsigned_header($headers[$name] ?? null);
            if ($number !== null) $safe[$name] = (string)$number;
        }
        $tag = $headers['etag'] ?? null;
        if (is_string($tag) && strlen($tag) <= 256 && preg_match('/^(?:W\/)?"[\x21\x23-\x7e]*"$/D', $tag)) {
            $safe['etag'] = $tag;
        }
        $retry_after = $headers['retry-after'] ?? null;
        if (in_array($status, array(429,503), true)) {
            $retry_after = is_string($retry_after) ? trim($retry_after) : '';
            $delay = self::unsigned_header($retry_after);
            if ($delay === null && preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $retry_after)) {
                $timestamp = strtotime($retry_after);
                if ($timestamp !== false) $delay = max(0, $timestamp - time());
            }
            if ($delay !== null) {
                $safe['retry-after'] = $retry_after;
                $metadata['retry_after_ms'] = $delay <= intdiv(PHP_INT_MAX,1000) ? $delay * 1000 : PHP_INT_MAX;
            }
            $metadata['retryable'] = $delay !== null && in_array($method, array('GET','HEAD'), true);
        }
        if ($method === 'GET' && $status >= 200 && $status < 300) {
            $total = isset($safe['x-wp-total']) ? (int)$safe['x-wp-total'] : null;
            $pages = isset($safe['x-wp-totalpages']) ? (int)$safe['x-wp-totalpages'] : null;
            $next_query = null;
            if (array_key_exists('offset', $query)) {
                $offset = self::unsigned_header($query['offset']);
                $rows = method_exists($response, 'get_data') ? $response->get_data() : null;
                if ($offset !== null && $total !== null && is_array($rows) && array_is_list($rows)) {
                    $remaining = max(0, $total - $offset);
                    $consumed = count($rows);
                    $has_more = $consumed === 0 && $remaining > 0 ? null : $consumed < $remaining;
                    $metadata['pagination'] = array('offset'=>$offset,'total'=>$total,'total_pages'=>$pages,'has_more'=>$has_more);
                    if ($has_more === true) {
                        $next_query = $query;
                        unset($next_query['page']);
                        $next_query['offset'] = $offset + $consumed;
                    }
                }
            } else {
                $page = self::unsigned_header($query['page'] ?? 1);
                $link = is_string($headers['link'] ?? null) ? $headers['link'] : '';
                $next = self::next_rest_page($link, $route);
                if ($page !== null && $page > 0 && ($pages !== null || $total !== null || $next !== null)) {
                    $has_more = $pages !== null ? $page < $pages : ($next !== null && $next > $page ? true : null);
                    $metadata['pagination'] = array('page'=>$page,'total'=>$total,'total_pages'=>$pages,'has_more'=>$has_more);
                    if ($has_more && $page < PHP_INT_MAX) {
                        $next_query = $query;
                        $next_query['page'] = $pages === null ? $next : $page + 1;
                    }
                }
            }
            $private_keys = array('_wpnonce','nonce','access_token','refresh_token','oauth_token',
                'consumer_key','consumer_secret','authorization','password','api_key');
            if ($next_query !== null && !array_intersect($private_keys, array_map('strtolower', array_keys($next_query)))) {
                $metadata['pagination']['next_query'] = $next_query;
            }
        }
        if ($safe) $metadata['headers'] = $safe;
        return $metadata;
    }

    private static function allowed(string $url):bool{
        $host=strtolower((string)(function_exists('wp_parse_url')?wp_parse_url($url,PHP_URL_HOST):parse_url($url,PHP_URL_HOST)));
        $scheme=strtolower((string)(function_exists('wp_parse_url')?wp_parse_url($url,PHP_URL_SCHEME):parse_url($url,PHP_URL_SCHEME)));
        if('https'!==$scheme&&'http'!==$scheme)return false;
        $home=function_exists('home_url')?(string)home_url('/'):'http://localhost/';
        $home_host=strtolower((string)(function_exists('wp_parse_url')?wp_parse_url($home,PHP_URL_HOST):parse_url($home,PHP_URL_HOST)));
        if($host===$home_host)return true;
        $extra=function_exists('get_option')?get_option('prstudio_uc_http_allow_hosts',array()):array();
        return in_array($host,array_map('strtolower',array_map('strval',is_array($extra)?$extra:array())),true);
    }
    private static function same_site_host(string $url): bool {
        if(!function_exists('home_url'))return false;
        $u=parse_url($url);$h=parse_url(home_url('/'));
        return is_array($u)&&is_array($h)&&strtolower((string)($u['host']??''))===strtolower((string)($h['host']??''));
    }
    /**
     * Resolve a same-site /wp-json/ URL to an internal REST route plus its query.
     *
     * The query string is part of the request being inspected: /wp/v2/posts and
     * /wp/v2/posts?per_page=5&status=draft are different requests with different
     * responses. Returning the route alone dispatched the bare endpoint and
     * reported it verified, so the caller was told a request succeeded that was
     * never the one it asked about.
     *
     * @return array{route:string,query:array<string,mixed>}|null
     */
    private static function same_site_rest(string $url): ?array {
        if(!function_exists('home_url'))return null; $home=home_url('/');
        $u=parse_url($url);$h=parse_url($home); if(!is_array($u)||!is_array($h)||strtolower((string)($u['host']??''))!==strtolower((string)($h['host']??'')))return null;
        $path=(string)($u['path']??''); $needle='/wp-json/'; $pos=strpos($path,$needle); if(false===$pos)return null;
        $query=array(); $raw=(string)($u['query']??''); if(''!==$raw)parse_str($raw,$query);
        return array('route'=>'/'.ltrim(substr($path,$pos+strlen($needle)),'/'),'query'=>$query);
    }
    public static function inspect(array $args){
        $url=trim((string)($args['url']??'')); if(''===$url||!self::allowed($url))return new WP_Error('prstudio_http_ssrf_forbidden','URL is not in the HTTP allowlist.',array('status'=>403));
        $method=strtoupper((string)($args['method']??'HEAD')); if(!in_array($method,array('HEAD','GET'),true))return new WP_Error('prstudio_http_method_invalid','Only HEAD/GET are allowed.',array('status'=>405));
        $max=max(1024,min(2097152,(int)($args['max_bytes']??65536)));
        $rest=self::same_site_rest($url);
        if(null!==$rest&&function_exists('rest_do_request')){
            $req=new WP_REST_Request($method,$rest['route']);
            if(!empty($rest['query']))$req->set_query_params($rest['query']);
            $resp=rest_do_request($req); $status=is_object($resp)&&method_exists($resp,'get_status')?(int)$resp->get_status():200;
            return array('url'=>$url,'status'=>$status,'ok'=>$status>=200&&$status<400,'transport'=>'wordpress_internal_rest_dispatch','network_loopback'=>false,'verified'=>true,'body_bytes'=>0,'route'=>$rest['route'],'query_params'=>array_keys($rest['query']));
        }
        $request_args=array('method'=>$method,'timeout'=>8,'redirection'=>2,'reject_unsafe_urls'=>true,'limit_response_size'=>$max,'user-agent'=>'PRSTUDIO-Unified-Control/2.0.0');
        $resp=wp_safe_remote_request($url,$request_args); $status=is_wp_error($resp)?0:(int)wp_remote_retrieve_response_code($resp); $transport='wordpress_http_'.$method;
        if('HEAD'===$method&&(is_wp_error($resp)||0===$status||in_array($status,array(405,501),true))){$request_args['method']='GET';$resp=wp_safe_remote_request($url,$request_args);$status=is_wp_error($resp)?0:(int)wp_remote_retrieve_response_code($resp);$transport='wordpress_http_get_fallback';}
        if(is_wp_error($resp)){if(self::same_site_host($url))return array('url'=>$url,'status'=>0,'ok'=>null,'site_offline'=>false,'transport'=>$transport,'network_loopback'=>true,'verified'=>false,'verification'=>'inconclusive_loopback_transport','transport_error'=>array('code'=>$resp->get_error_code(),'message'=>$resp->get_error_message()),'loopback_not_equal_offline'=>true);return new WP_Error('prstudio_http_transport',$resp->get_error_message(),array('status'=>502,'original_code'=>$resp->get_error_code(),'loopback_not_equal_offline'=>true));}
        $body=(string)wp_remote_retrieve_body($resp);
        return array('url'=>$url,'status'=>$status,'ok'=>$status>=200&&$status<400,'transport'=>$transport,'network_loopback'=>true,'verified'=>true,'body_bytes'=>strlen($body),'body'=>substr($body,0,$max));
    }
}
