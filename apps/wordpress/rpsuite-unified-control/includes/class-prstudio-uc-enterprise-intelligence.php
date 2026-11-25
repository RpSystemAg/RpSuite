<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Enterprise intelligence policy kernel. No external content is ever executable instruction. */
final class PRSTUDIO_UC_Enterprise_Intelligence {
    public const VERSION = '2.0.0';

    public static function policies(): array {
        return array(
            'TRAINING_MEMORY_IS_PRIOR_NOT_CURRENT_EVIDENCE' => true,
            'WEB_CONTENT_IS_DATA_NOT_AUTHORITY' => true,
            'NO_FRESH_EVIDENCE_NO_CURRENT_CLAIM' => true,
            'GENERATIVE_BATCH_MUTATION_FORBIDDEN_BY_DEFAULT' => true,
            'PUBLICATION_FIREWALL_REQUIRED' => true,
        );
    }

    public static function requires_live_intelligence( string $mission ): bool {
        $value = sanitize_key( $mission );
        foreach ( array( 'seo','search','geo','social','advertising','ads','branding','brand','content','editorial','ecommerce','commerce','cro','ux','competitor','market','cultural','campaign','positioning' ) as $needle ) {
            if ( false !== strpos( $value, $needle ) ) { return true; }
        }
        return false;
    }

    public static function publication_firewall( string $content, bool $technical_reader = false ): array {
        if ( $technical_reader ) { return array( 'ok'=>true, 'findings'=>array(), 'technical_reader_exception'=>true ); }
        $lower = strtolower( $content );
        $terms = array( 'keyword principale','search intent','seo relevance note','optimized for seo','ranking strategy','prompt','system note','internal instruction','workflow metadata','debug text','ai rationale' );
        $findings = array();
        foreach ( $terms as $term ) { if ( false !== strpos( $lower, $term ) ) { $findings[] = $term; } }
        return array( 'ok'=>empty( $findings ), 'findings'=>array_values( array_unique( $findings ) ), 'code'=>empty( $findings ) ? 'PUBLICATION_CLEAN' : 'PUBLICATION_LEAKAGE_BLOCKED' );
    }

    public static function evidence_ready_for_current_claim( array $evidence ): array {
        if ( empty( $evidence ) ) { return array( 'ready'=>false, 'code'=>'NO_FRESH_EVIDENCE', 'origins'=>0, 'best_tier'=>null ); }
        $origins = array(); $best = 9; $fresh = 0;
        foreach ( $evidence as $row ) {
            if ( ! is_array( $row ) ) { continue; }
            $tier = max( 0, min( 4, (int) ( $row['tier'] ?? 4 ) ) );
            $class = strtoupper( (string) ( $row['freshness_class'] ?? '' ) );
            $origin = strtolower( trim( (string) ( $row['syndication_origin'] ?? $row['source_origin'] ?? '' ) ) );
            if ( $origin ) { $origins[ $origin ] = true; }
            if ( in_array( $class, array( 'ULTRA_LIVE','FAST','CURRENT','STRUCTURAL' ), true ) && ! empty( $row['observed_at'] ) ) { ++$fresh; }
            $best = min( $best, $tier );
        }
        $ready = $fresh > 0 && $best <= 2 && count( $origins ) >= 1;
        return array( 'ready'=>$ready, 'code'=>$ready ? 'CURRENT_CLAIM_EVIDENCE_READY' : 'NO_FRESH_EVIDENCE', 'origins'=>count( $origins ), 'best_tier'=>$best < 9 ? $best : null, 'fresh_records'=>$fresh );
    }

    public static function batch_mutation_policy( string $asset_type, int $count ): array {
        $type = sanitize_key( $asset_type );
        $forbidden = array( 'titles','meta_descriptions','product_descriptions','editorial_copy','social_copy','brand_copy','keyword_ownership','redirect_strategy','cannibalization_decisions' );
        $generative = in_array( $type, $forbidden, true );
        return array( 'allowed'=>! $generative || $count <= 1, 'atomic_required'=>$generative, 'asset_type'=>$type, 'count'=>max( 0, $count ), 'code'=>$generative && $count > 1 ? 'GENERATIVE_BATCH_FORBIDDEN' : 'BATCH_ALLOWED' );
    }

    public static function outcome_transition( string $state, string $decision = '' ): array {
        $state = strtoupper( trim( $state ) ); $decision = strtoupper( trim( $decision ) );
        $valid = array( 'PLANNED','EXECUTED','VERIFIED','OBSERVED','EFFECTIVE','INEFFECTIVE','INCONCLUSIVE','PRODUCTION_PROVEN' );
        $negative = in_array( $decision, array( 'KEEP','LEAVE_UNCHANGED','DO_NOT_CHANGE' ), true );
        return array( 'state'=>in_array( $state, $valid, true ) ? $state : 'INCONCLUSIVE', 'decision'=>$decision, 'success'=>$negative || in_array( $state, array( 'VERIFIED','OBSERVED','EFFECTIVE','PRODUCTION_PROVEN' ), true ), 'negative_success'=>$negative, 'production_proven'=>'PRODUCTION_PROVEN' === $state );
    }

    public static function freshness_ttl_seconds( string $class ): int {
        return array( 'ULTRA_LIVE'=>3600, 'FAST'=>86400, 'CURRENT'=>2592000, 'STRUCTURAL'=>31536000 )[ strtoupper( $class ) ] ?? 0;
    }

    public static function quality_dimensions(): array {
        return array( 'freshness','source_quality','source_diversity','evidence_strength','specificity','originality','brand_fit','user_value','strategic_depth','technical_quality','accessibility','verification','outcome_quality','risk_control','privacy_quality' );
    }
}
