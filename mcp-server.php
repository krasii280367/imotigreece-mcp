<?php
/**
 * Remote MCP server for imotigreece.com — Streamable HTTP transport.
 *
 * Endpoint: https://imotigreece.com/mcp/ (rewritten to this file).
 * Auth: static Bearer token from config.php (not stored in the repository).
 * Tools: read-only property search, market statistics, property details.
 *
 * The SDK (logiscape/mcp-sdk-php) handles JSON-RPC, protocol negotiation and
 * the stateless Streamable HTTP model. WordPress is bootstrapped lazily, only
 * when a tool callback actually needs listing data.
 *
 * @package Imotigreece\MCP
 */

declare( strict_types = 1 );

define( 'IG_MCP', true );

$ig_mcp_root = __DIR__;

/* Configuration: config.php (deployment secret) overrides these defaults;
   environment variables are supported for other deployments. */
$ig_mcp_config = array(
	'token'           => (string) getenv( 'IG_MCP_TOKEN' ),
	'site_root'       => (string) getenv( 'IG_MCP_SITE_ROOT' ),
	'rate_limit'      => 120,
	'rate_window'     => 60,
	'max_body_bytes'  => 65536,
	'allowed_origins' => array( 'imotigreece.com', 'www.imotigreece.com', 'claude.ai', 'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'www.perplexity.ai', 'localhost', '127.0.0.1' ),
);
if ( '' === $ig_mcp_config['site_root'] ) {
	$ig_mcp_config['site_root'] = dirname( __DIR__ );
}
$ig_mcp_config_file = __DIR__ . '/config.php';
if ( is_file( $ig_mcp_config_file ) ) {
	$ig_mcp_loaded = require $ig_mcp_config_file;
	if ( is_array( $ig_mcp_loaded ) ) {
		$ig_mcp_config = array_merge( $ig_mcp_config, $ig_mcp_loaded );
	}
}
$ig_mcp_public = defined( 'IG_MCP_PUBLIC' ) && IG_MCP_PUBLIC;

if ( '' === (string) $ig_mcp_config['token'] && ! $ig_mcp_public ) {
	http_response_code( 500 );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo '{"jsonrpc":"2.0","error":{"code":-32603,"message":"Server token is not configured."},"id":null}';
	exit;
}

error_reporting( E_ERROR | E_PARSE );
ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '1' );
@mkdir( $ig_mcp_root . '/logs', 0755, true );
ini_set( 'error_log', $ig_mcp_root . '/logs/mcp-error.log' );

header( 'X-Content-Type-Options: nosniff' );
header( 'Cache-Control: no-store' );

/**
 * Send a JSON error and stop.
 *
 * @param int   $status  HTTP status.
 * @param int   $code    JSON-RPC error code.
 * @param string $message Human message (no secrets).
 */
function ig_mcp_fail( int $status, int $code, string $message ): void {
	http_response_code( $status );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode(
		array(
			'jsonrpc' => '2.0',
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
			'id'      => null,
		),
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
	exit;
}

/**
 * Client IP for rate limiting. Uses REMOTE_ADDR only (no proxy trust).
 */
function ig_mcp_client_ip(): string {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
}

/**
 * Simple per-IP sliding window stored in a file (shared-hosting friendly).
 *
 * @param string $dir    Writable directory.
 * @param int    $limit  Max requests per window.
 * @param int    $window Window length in seconds.
 * @return int Seconds to wait when limited, 0 otherwise.
 */
function ig_mcp_rate_limited( string $dir, int $limit, int $window ): int {
	if ( $limit <= 0 || $window <= 0 ) {
		return 0;
	}
	$file = $dir . '/rate_' . sha1( ig_mcp_client_ip() ) . '.json';
	$now  = time();

	$fp = @fopen( $file, 'c+' );
	if ( ! $fp ) {
		return 0; // Fail open rather than break the endpoint.
	}
	if ( ! flock( $fp, LOCK_EX ) ) {
		fclose( $fp );
		return 0;
	}
	$raw = stream_get_contents( $fp );
	$row = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
	if ( ! is_array( $row ) || ! isset( $row['start'], $row['count'] ) ) {
		$row = array( 'start' => $now, 'count' => 0 );
	}
	if ( $now - (int) $row['start'] >= $window ) {
		$row = array( 'start' => $now, 'count' => 0 );
	}
	$row['count'] = (int) $row['count'] + 1;
	ftruncate( $fp, 0 );
	rewind( $fp );
	fwrite( $fp, (string) json_encode( $row ) );
	fflush( $fp );
	flock( $fp, LOCK_UN );
	fclose( $fp );

	if ( $row['count'] > $limit ) {
		return max( 1, (int) $row['start'] + $window - $now );
	}
	return 0;
}

/**
 * Read the bearer token from whatever header name Apache exposes.
 */
function ig_mcp_authorization_header(): string {
	foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
		if ( ! empty( $_SERVER[ $key ] ) ) {
			return trim( (string) $_SERVER[ $key ] );
		}
	}
	if ( function_exists( 'apache_request_headers' ) ) {
		$headers = apache_request_headers();
		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'Authorization' ) ) {
					return trim( (string) $value );
				}
			}
		}
	}
	return '';
}

/* -------------------------------------------------------------------------
 * Gate: only POST JSON, Bearer token, sane body size, rate limit.
 * ---------------------------------------------------------------------- */

if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
	header( 'Allow: POST' );
	ig_mcp_fail( 405, -32600, 'Method not allowed. Use POST.' );
}

$ig_mcp_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ( $ig_mcp_length > (int) $ig_mcp_config['max_body_bytes'] ) {
	ig_mcp_fail( 413, -32600, 'Request body too large.' );
}

$ig_mcp_public    = defined( 'IG_MCP_PUBLIC' ) && IG_MCP_PUBLIC;
$ig_mcp_limit     = $ig_mcp_public
	? min( 60, max( 1, (int) $ig_mcp_config['rate_limit'] ) )
	: (int) $ig_mcp_config['rate_limit'];
$ig_mcp_wait = ig_mcp_rate_limited(
	__DIR__ . '/mcp_data',
	$ig_mcp_limit,
	(int) $ig_mcp_config['rate_window']
);
if ( $ig_mcp_wait > 0 ) {
	header( 'Retry-After: ' . $ig_mcp_wait );
	ig_mcp_fail( 429, -32000, 'Too many requests. Retry later.' );
}

if ( ! $ig_mcp_public ) {
	$ig_mcp_auth = ig_mcp_authorization_header();
	if ( ! preg_match( '/^Bearer\s+(\S+)$/i', $ig_mcp_auth, $ig_mcp_match )
		|| ! hash_equals( (string) $ig_mcp_config['token'], (string) $ig_mcp_match[1] ) ) {
		header( 'WWW-Authenticate: Bearer realm="imotigreece-mcp"' );
		ig_mcp_fail( 401, -32001, 'Unauthorized.' );
	}
}

require $ig_mcp_root . '/vendor/autoload.php';

use Mcp\Server\McpServer;
use Mcp\Server\Transport\Http\FileSessionStore;

/* -------------------------------------------------------------------------
 * WordPress data layer (loaded lazily, read-only).
 * ---------------------------------------------------------------------- */

/**
 * Boot WordPress once for tool callbacks.
 */
function ig_mcp_wp(): void {
	static $loaded = false;
	if ( $loaded ) {
		return;
	}
	$root = defined( 'IG_MCP_SITE_ROOT' ) ? IG_MCP_SITE_ROOT : dirname( __DIR__ );
	require $root . '/wp-load.php';
	$loaded = true;
}

define( 'IG_MCP_SITE_ROOT', (string) $ig_mcp_config['site_root'] );

/**
 * Map a region name to a tax query. Returns an array with either 'tax_query'
 * or 'error'. An empty tax_query means all regions; 'athos' resolves to an
 * empty result set because there are no listings on the monastic peninsula.
 *
 * @param string $region Raw region.
 * @return array{0:?array,1:?string}
 */
function ig_mcp_region_filter( string $region ): array {
	$region = trim( $region );
	if ( '' === $region ) {
		return array( null, null );
	}

	$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $region, 'UTF-8' ) : strtolower( $region );
	$key = str_replace( array( ' ', '_' ), '-', $key );

	$city_groups = array(
		'kassandra'    => array( 'pefkokhori', 'polihrono', 'hanioti', 'nea_skioni', 'mola_kaliva', 'kacandria', 'posidi', 'nea_fokea', 'siviri', 'kalithea', 'kriopigi', 'sani', 'fourka', 'nea-potidea', 'paliouri' ),
		'kasandra'     => array( 'pefkokhori', 'polihrono', 'hanioti', 'nea_skioni', 'mola_kaliva', 'kacandria', 'posidi', 'nea_fokea', 'siviri', 'kalithea', 'kriopigi', 'sani', 'fourka', 'nea-potidea', 'paliouri' ),
		'касандра'     => array( 'pefkokhori', 'polihrono', 'hanioti', 'nea_skioni', 'mola_kaliva', 'kacandria', 'posidi', 'nea_fokea', 'siviri', 'kalithea', 'kriopigi', 'sani', 'fourka', 'nea-potidea', 'paliouri' ),
		'ситония'      => array( 'nikiti', 'neos_marmaris', 'kriaritsi' ),
		'sithonia'     => array( 'nikiti', 'neos_marmaris', 'kriaritsi' ),
		'nea-kalikratia' => array( 'nea-kalikratia', 'nea_mudania', 'nea-iraklia', 'sozopoli', 'gerakini' ),
		'каликратия'   => array( 'nea-kalikratia', 'nea_mudania', 'nea-iraklia', 'sozopoli', 'gerakini' ),
		'неа-каликратия' => array( 'nea-kalikratia', 'nea_mudania', 'nea-iraklia', 'sozopoli', 'gerakini' ),
		'continental'  => array( 'nea-kalikratia', 'nea_mudania', 'nea-iraklia', 'sozopoli', 'gerakini' ),
		'континентална' => array( 'nea-kalikratia', 'nea_mudania', 'nea-iraklia', 'sozopoli', 'gerakini' ),
	);

	$state_map = array(
		'solun'       => 'thessaloniki',
		'солун'       => 'thessaloniki',
		'thessaloniki' => 'thessaloniki',
		'halkidiki'   => 'halkidiki',
		'халкидики'   => 'halkidiki',
	);

	if ( isset( $state_map[ $key ] ) ) {
		$term = get_term_by( 'slug', $state_map[ $key ], 'property-state' );
		if ( ! $term ) {
			$term = get_term_by( 'name', ucfirst( $state_map[ $key ] ), 'property-state' );
		}
		if ( $term ) {
			return array(
				array(
					'taxonomy' => 'property-state',
					'field'    => 'term_id',
					'terms'    => array( (int) $term->term_id ),
				),
				null,
			);
		}
	}

	if ( isset( $city_groups[ $key ] ) ) {
		return array(
			array(
				'taxonomy' => 'property-city',
				'field'    => 'slug',
				'terms'    => $city_groups[ $key ],
			),
			null,
		);
	}

	if ( in_array( $key, array( 'athos', 'атон', 'атонски', 'mount-athos' ), true ) ) {
		return array(
			array(
				'taxonomy' => 'property-city',
				'field'    => 'slug',
				'terms'    => array( 'ierissos' ),
			),
			null,
		);
	}

	/* Free text: try a city term by slug or name. */
	$term = get_term_by( 'slug', sanitize_title( $region ), 'property-city' );
	if ( ! $term ) {
		$term = get_term_by( 'name', $region, 'property-city' );
	}
	if ( $term ) {
		return array(
			array(
				'taxonomy' => 'property-city',
				'field'    => 'term_id',
				'terms'    => array( (int) $term->term_id ),
			),
			null,
		);
	}

	return array( null, 'unknown_region' );
}

/**
 * Resolve a property-type argument (slug or name) to a term ID.
 *
 * @return array{0:?int,1:?string}
 */
function ig_mcp_type_filter( string $type ): array {
	$type = trim( $type );
	if ( '' === $type ) {
		return array( null, null );
	}
	$term = get_term_by( 'slug', sanitize_title( $type ), 'property-type' );
	if ( ! $term ) {
		$term = get_term_by( 'name', $type, 'property-type' );
	}
	if ( ! $term ) {
		return array( null, 'unknown_type' );
	}
	return array( (int) $term->term_id, null );
}

/**
 * Build the shared WP_Query arguments for a set of filters.
 *
 * @return array{args:array,error:?string,empty:bool}
 */
function ig_mcp_query_args( string $region, float $min_price, float $max_price, string $type, int $limit ): array {
	ig_mcp_wp();

	$empty = false;
	$tax   = array();

	list( $region_tax, $region_error ) = ig_mcp_region_filter( $region );
	if ( 'no_listings' === $region_error ) {
		$empty = true;
	} elseif ( 'unknown_region' === $region_error ) {
		return array( 'args' => array(), 'error' => 'unknown_region', 'empty' => true );
	} elseif ( is_array( $region_tax ) ) {
		$tax[] = $region_tax;
	}

	list( $type_id, $type_error ) = ig_mcp_type_filter( $type );
	if ( 'unknown_type' === $type_error ) {
		return array( 'args' => array(), 'error' => 'unknown_type', 'empty' => true );
	}
	if ( $type_id ) {
		$tax[] = array(
			'taxonomy' => 'property-type',
			'field'    => 'term_id',
			'terms'    => array( $type_id ),
		);
	}

	$sold = get_term_by( 'name', 'Продаден', 'property-label' );
	if ( $sold ) {
		$tax[] = array(
			'taxonomy' => 'property-label',
			'field'    => 'term_id',
			'terms'    => array( (int) $sold->term_id ),
			'operator' => 'NOT IN',
		);
	}

	$meta = array();
	if ( $min_price > 0 ) {
		$meta[] = array(
			'key'     => 'real_estate_property_price',
			'value'   => $min_price,
			'compare' => '>=',
			'type'    => 'NUMERIC',
		);
	}
	if ( $max_price > 0 ) {
		$meta[] = array(
			'key'     => 'real_estate_property_price',
			'value'   => $max_price,
			'compare' => '<=',
			'type'    => 'NUMERIC',
		);
	}

	$args = array(
		'post_type'      => 'property',
		'post_status'    => 'publish',
		'posts_per_page' => max( 1, min( 20, $limit ) ),
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'orderby'        => 'date',
		'order'          => 'DESC',
	);

	if ( $tax ) {
		$args['tax_query'] = array_merge( array( 'relation' => 'AND' ), $tax );
	}
	if ( $meta ) {
		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta );
	}

	return array( 'args' => $args, 'error' => null, 'empty' => $empty );
}

/**
 * One property summary (public fields only).
 *
 * @param int $id Property ID.
 * @return array<string,mixed>
 */
function ig_mcp_property_summary( int $id ): array {
	$price  = (float) get_post_meta( $id, 'real_estate_property_price', true );
	$size   = (float) get_post_meta( $id, 'real_estate_property_size', true );
	$land   = (float) get_post_meta( $id, 'real_estate_property_land', true );
	$image  = '';
	$images = (string) get_post_meta( $id, 'real_estate_property_images', true );
	if ( '' !== $images ) {
		$first = (int) strtok( $images, '|' );
		if ( $first > 0 ) {
			$image = (string) wp_get_attachment_image_url( $first, 'large' );
		}
	}
	if ( '' === $image ) {
		$thumb = (int) get_post_thumbnail_id( $id );
		if ( $thumb > 0 ) {
			$image = (string) wp_get_attachment_image_url( $thumb, 'large' );
		}
	}

	$geo      = null;
	$location = maybe_unserialize( get_post_meta( $id, 'real_estate_property_location', true ) );
	if ( is_array( $location ) && ! empty( $location['location'] ) ) {
		$parts = array_map( 'trim', explode( ',', (string) $location['location'], 2 ) );
		if ( 2 === count( $parts ) && is_numeric( $parts[0] ) && is_numeric( $parts[1] ) ) {
			$geo = array( 'latitude' => (float) $parts[0], 'longitude' => (float) $parts[1] );
		}
	}

	$city  = wp_get_post_terms( $id, 'property-city', array( 'fields' => 'names' ) );
	$state = wp_get_post_terms( $id, 'property-state', array( 'fields' => 'names' ) );
	$type  = wp_get_post_terms( $id, 'property-type', array( 'fields' => 'names' ) );

	$description = trim( wp_strip_all_tags( (string) get_post_field( 'post_excerpt', $id ) ) );
	if ( '' === $description ) {
		$description = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) get_post_field( 'post_content', $id ) ) ) );
	}
	$description = mb_substr( $description, 0, 320 );

	return array(
		'id'            => $id,
		'title'         => wp_strip_all_tags( (string) get_the_title( $id ) ),
		'url'           => get_permalink( $id ),
		'price'         => $price > 0 ? $price : null,
		'currency'      => 'EUR',
		'size_m2'       => $size > 0 ? $size : null,
		'land_m2'       => $land > 0 ? $land : null,
		'rooms'         => (int) get_post_meta( $id, 'real_estate_property_rooms', true ),
		'bedrooms'      => (int) get_post_meta( $id, 'real_estate_property_bedrooms', true ),
		'bathrooms'     => (int) get_post_meta( $id, 'real_estate_property_bathrooms', true ),
		'year'          => (int) get_post_meta( $id, 'real_estate_property_year', true ),
		'city'          => is_array( $city ) && $city ? $city[0] : '',
		'region'        => is_array( $state ) && $state ? $state[0] : '',
		'type'          => is_array( $type ) && $type ? $type[0] : '',
		'image'         => $image,
		'geo'           => $geo,
		'description'   => $description,
		'updated'       => get_the_modified_date( 'c', $id ),
	);
}

/**
 * Median of a numeric list.
 *
 * @param float[] $values Values.
 * @return float|null
 */
function ig_mcp_median( array $values ): ?float {
	$values = array_values( array_filter( $values, static function ( $v ) {
		return null !== $v && is_numeric( $v );
	} ) );
	if ( ! $values ) {
		return null;
	}
	sort( $values, SORT_NUMERIC );
	$count = count( $values );
	$mid   = intdiv( $count, 2 );
	if ( 0 === $count % 2 ) {
		return round( ( (float) $values[ $mid - 1 ] + (float) $values[ $mid ] ) / 2, 2 );
	}
	return (float) $values[ $mid ];
}

/* -------------------------------------------------------------------------
 * Tools.
 * ---------------------------------------------------------------------- */

$server = new McpServer( 'imotigreece-property-search' );

$server
	->httpOptions(
		array(
			'shared_hosting'  => true,
			'enable_sse'      => false,
			'session_timeout' => 3600,
			'max_queue_size'  => 100,
			'server_header'   => 'imotigreece-mcp/1.0.0',
			'allowed_origins' => (array) $ig_mcp_config['allowed_origins'],
		)
	)
	->sessionStore( new FileSessionStore( __DIR__ . '/mcp_sessions' ) )
	->tool(
		'search_properties',
		'Search published property listings on imotigreece.com in Halkidiki and Thessaloniki by region, price and property type. Returns id, title, URL, price in EUR, size, rooms, city, region, type, image and coordinates.',
		static function ( string $region = '', float $max_price = 0.0, float $min_price = 0.0, string $property_type = '', int $limit = 10 ): string {
			$built = ig_mcp_query_args( $region, $min_price, $max_price, $property_type, $limit );
			if ( $built['error'] ) {
				return (string) wp_json_encode( array( 'error' => $built['error'] ), JSON_UNESCAPED_UNICODE );
			}
			if ( $built['empty'] ) {
				return (string) wp_json_encode(
					array(
						'region'  => $region,
						'count'   => 0,
						'results' => array(),
						'note'    => 'No property listings are currently published in this region (the monastic territory of Mount Athos is not a property market; the coastal villages are covered by other regions).',
					),
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				);
			}

			$query = new WP_Query( $built['args'] );
			$items = array();
			foreach ( (array) $query->posts as $post_id ) {
				$items[] = ig_mcp_property_summary( (int) $post_id );
			}
			wp_reset_postdata();

			return (string) wp_json_encode(
				array(
					'region'  => $region,
					'count'   => count( $items ),
					'results' => $items,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			);
		},
		title: 'Search properties',
		inputSchema: array(
			'properties' => array(
				'region'        => array( 'type' => 'string', 'description' => 'Region or city: kassandra, sithonia, nea-kalikratia, thessaloniki (Солун), athos, halkidiki, or a city name/slug.' ),
				'max_price'     => array( 'type' => 'number', 'minimum' => 0, 'description' => 'Maximum price in EUR.' ),
				'min_price'     => array( 'type' => 'number', 'minimum' => 0, 'description' => 'Minimum price in EUR.' ),
				'property_type' => array( 'type' => 'string', 'description' => 'Property type name or slug, e.g. Апартамент, Вила, Парцел, Самостоятелна къща.' ),
				'limit'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10, 'description' => 'Maximum number of results (1-20).' ),
			),
			'required'   => array(),
		),
		annotations: array(
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'idempotentHint'  => true,
			'openWorldHint'   => false,
		),
	)
	->tool(
		'get_market_stats',
		'Return current portfolio market statistics for a region: number of published listings, min/max/median price, median price per square metre for residential properties, top cities and property types, and the date of the data.',
		static function ( string $region = '' ): string {
			$built = ig_mcp_query_args( $region, 0.0, 0.0, '', 20 );
			if ( $built['error'] ) {
				return (string) wp_json_encode( array( 'error' => $built['error'] ), JSON_UNESCAPED_UNICODE );
			}
			if ( $built['empty'] ) {
				return (string) wp_json_encode(
					array(
						'region'  => $region,
						'count'   => 0,
						'note'    => 'No published listings in this region.',
						'as_of'   => current_time( 'Y-m-d' ),
					),
					JSON_UNESCAPED_UNICODE
				);
			}

			$cache_key = 'ig_mcp_stats_' . md5( strtolower( trim( $region ) ) );
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return (string) wp_json_encode( $cached, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}

			$args                   = $built['args'];
			$args['posts_per_page'] = -1;
			$args['fields']         = 'ids';
			$query                  = new WP_Query( $args );
			$ids                    = array_map( 'intval', (array) $query->posts );
			wp_reset_postdata();

			$prices      = array();
			$ppm         = array();
			$cities      = array();
			$types       = array();
			$residential = array( 'Апартамент', 'Вила', 'Самостоятелна къща', 'Мезонет', 'Къща в комплекс' );

			foreach ( $ids as $id ) {
				$price = (float) get_post_meta( $id, 'real_estate_property_price', true );
				$size  = (float) get_post_meta( $id, 'real_estate_property_size', true );
				if ( $price > 0 ) {
					$prices[] = $price;
				}
				$terms = wp_get_post_terms( $id, 'property-type', array( 'fields' => 'names' ) );
				$type  = is_array( $terms ) && $terms ? (string) $terms[0] : '';
				if ( '' !== $type ) {
					$types[ $type ] = ( $types[ $type ] ?? 0 ) + 1;
				}
				if ( $price > 0 && $size > 0 && '' !== $type && in_array( $type, $residential, true ) ) {
					$ppm[] = $price / $size;
				}
				$terms = wp_get_post_terms( $id, 'property-city', array( 'fields' => 'names' ) );
				$city  = is_array( $terms ) && $terms ? (string) $terms[0] : '';
				if ( '' !== $city ) {
					$cities[ $city ] = ( $cities[ $city ] ?? 0 ) + 1;
				}
			}

			arsort( $cities );
			arsort( $types );

			$data = array(
				'region'          => '' !== trim( $region ) ? $region : 'all',
				'listings'        => count( $ids ),
				'price_min'       => $prices ? min( $prices ) : null,
				'price_max'       => $prices ? max( $prices ) : null,
				'price_median'    => ig_mcp_median( $prices ),
				'ppm_median'      => ig_mcp_median( $ppm ),
				'ppm_sample_size' => count( $ppm ),
				'top_cities'      => array_slice( $cities, 0, 8, true ),
				'top_types'       => array_slice( $types, 0, 8, true ),
				'currency'        => 'EUR',
				'as_of'           => current_time( 'Y-m-d' ),
				'source'          => 'imotigreece.com portfolio (published listings)',
			);
			set_transient( $cache_key, $data, 30 * MINUTE_IN_SECONDS );

			return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		},
		title: 'Market statistics',
		inputSchema: array(
			'properties' => array(
				'region' => array( 'type' => 'string', 'description' => 'Region or city: kassandra, sithonia, nea-kalikratia, thessaloniki, athos, halkidiki, or a city name/slug. Empty = all published listings.' ),
			),
			'required'   => array(),
		),
		annotations: array(
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'idempotentHint'  => true,
			'openWorldHint'   => false,
		),
	)
	->tool(
		'get_property_details',
		'Return full public details for one published property by its numeric id: price, size, land, rooms, year, address city/region, coordinates, gallery, features and a longer description.',
		static function ( int $id ): string {
			ig_mcp_wp();
			$post = get_post( $id );
			if ( ! $post || 'property' !== $post->post_type || 'publish' !== $post->post_status ) {
				return (string) wp_json_encode( array( 'error' => 'not_found' ), JSON_UNESCAPED_UNICODE );
			}
			$data    = ig_mcp_property_summary( $id );
			$gallery = array();
			$images  = (string) get_post_meta( $id, 'real_estate_property_images', true );
			if ( '' !== $images ) {
				foreach ( array_slice( explode( '|', $images ), 0, 10 ) as $attachment_id ) {
					$url = wp_get_attachment_image_url( (int) $attachment_id, 'large' );
					if ( $url ) {
						$gallery[] = $url;
					}
				}
			}
			$features = wp_get_post_terms( $id, 'property-feature', array( 'fields' => 'names' ) );
			$data['gallery']      = $gallery;
			$data['features']     = is_array( $features ) ? array_slice( $features, 0, 20 ) : array();
			$data['description']  = mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $post->post_content ) ) ), 0, 2000 );
			$data['video_url']    = (string) get_post_meta( $id, 'real_estate_property_video_url', true );
			$data['identity']     = (string) get_post_meta( $id, 'real_estate_property_identity', true );

			return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		},
		title: 'Property details',
		inputSchema: array(
			'properties' => array(
				'id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'WordPress property post id.' ),
			),
			'required'   => array( 'id' ),
		),
		annotations: array(
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'idempotentHint'  => true,
			'openWorldHint'   => false,
		),
	);

$server->runHttp();
