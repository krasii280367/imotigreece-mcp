<?php
/**
 * Stdio bridge for the hosted imotigreece MCP server.
 *
 * The production server lives at https://imotigreece.com/mcp/ and talks to
 * WordPress/ERE. This stdio entry point exposes the same tool catalogue to
 * stdio-only clients (MCP Inspector, Glama build introspection, local tools)
 * and forwards tool calls to the hosted endpoint.
 *
 * Environment:
 *   IG_MCP_ENDPOINT  default https://imotigreece.com/mcp/
 *   IG_MCP_TOKEN     bearer token (required only when a tool is called)
 *
 * Introspection (initialize / tools/list) works without network or token.
 *
 * @package Imotigreece\MCP
 */

declare( strict_types = 1 );

require __DIR__ . '/vendor/autoload.php';

use Mcp\Client\Client;
use Mcp\Server\McpServer;

/**
 * Forward one tool call to the hosted Streamable HTTP endpoint.
 *
 * @param string $tool Tool name.
 * @param array  $args Arguments.
 * @return string JSON string returned to the MCP client.
 */
function imotigreece_stdio_call( string $tool, array $args ): string {
	$endpoint = (string) ( getenv( 'IG_MCP_ENDPOINT' ) ?: 'https://imotigreece.com/mcp/' );
	$token    = (string) getenv( 'IG_MCP_TOKEN' );

	if ( '' === $token ) {
		return (string) json_encode(
			array(
				'error' => 'IG_MCP_TOKEN is not set. This stdio adapter is a bridge to ' . $endpoint . '; set the bearer token to call tools.',
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	$client = new Client();
	try {
		$session = $client->connect(
			$endpoint,
			array( 'Authorization' => 'Bearer ' . $token ),
			array( 'enableSse' => false, 'protocolMode' => 'auto' )
		);
		$result  = $session->callTool( $tool, $args );
		$text    = '';
		foreach ( $result->content as $content ) {
			if ( isset( $content->text ) ) {
				$text .= (string) $content->text;
			}
		}
		$client->close();

		return '' !== $text ? $text : (string) json_encode( array( 'error' => 'Empty response from hosted server.' ), JSON_UNESCAPED_UNICODE );
	} catch ( Throwable $e ) {
		try {
			$client->close();
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
		return (string) json_encode(
			array(
				'error'   => 'Hosted server call failed.',
				'details' => $e->getMessage(),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}
}

$search_schema = array(
	'properties' => array(
		'region'        => array( 'type' => 'string', 'description' => 'Region or city: kassandra, sithonia, nea-kalikratia, thessaloniki (Солун), athos, halkidiki, or a city name/slug.' ),
		'max_price'     => array( 'type' => 'number', 'minimum' => 0, 'description' => 'Maximum price in EUR.' ),
		'min_price'     => array( 'type' => 'number', 'minimum' => 0, 'description' => 'Minimum price in EUR.' ),
		'property_type' => array( 'type' => 'string', 'description' => 'Property type name or slug, e.g. Апартамент, Вила, Парцел.' ),
		'limit'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10, 'description' => 'Maximum number of results (1-20).' ),
	),
	'required'   => array(),
);

$stats_schema = array(
	'properties' => array(
		'region' => array( 'type' => 'string', 'description' => 'Region or city. Empty = all published listings.' ),
	),
	'required'   => array(),
);

$details_schema = array(
	'properties' => array(
		'id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'WordPress property post id.' ),
	),
	'required'   => array( 'id' ),
);

$read_only = array(
	'readOnlyHint'    => true,
	'destructiveHint' => false,
	'idempotentHint'  => true,
	'openWorldHint'   => false,
);

$server = new McpServer( 'imotigreece-property-search-stdio' );

$server
	->tool(
		'search_properties',
		'Search published property listings on imotigreece.com in Halkidiki and Thessaloniki by region, price and property type. Returns id, title, URL, price in EUR, size, rooms, city, region, type, image and coordinates.',
		static function ( string $region = '', float $max_price = 0.0, float $min_price = 0.0, string $property_type = '', int $limit = 10 ): string {
			return imotigreece_stdio_call(
				'search_properties',
				array(
					'region'        => $region,
					'max_price'     => $max_price,
					'min_price'     => $min_price,
					'property_type' => $property_type,
					'limit'         => $limit,
				)
			);
		},
		title: 'Search properties',
		inputSchema: $search_schema,
		annotations: $read_only,
	)
	->tool(
		'get_market_stats',
		'Return current portfolio market statistics for a region: number of published listings, min/max/median price, median price per square metre for residential properties, top cities and property types, and the date of the data.',
		static function ( string $region = '' ): string {
			return imotigreece_stdio_call( 'get_market_stats', array( 'region' => $region ) );
		},
		title: 'Market statistics',
		inputSchema: $stats_schema,
		annotations: $read_only,
	)
	->tool(
		'get_property_details',
		'Return full public details for one published property by its numeric id: price, size, land, rooms, year, city/region, coordinates, gallery, features and a longer description.',
		static function ( int $id ): string {
			return imotigreece_stdio_call( 'get_property_details', array( 'id' => $id ) );
		},
		title: 'Property details',
		inputSchema: $details_schema,
		annotations: $read_only,
	);

$server->run();
