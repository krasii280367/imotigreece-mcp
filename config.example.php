<?php
/**
 * Copy to config.php on the server and set a strong token, or set IG_MCP_TOKEN.
 * config.php is ignored by git.
 */
if ( ! defined( 'IG_MCP' ) ) { http_response_code( 404 ); exit; }

return array(
	'token'           => 'replace-with-a-64-character-random-token',
	'site_root'       => dirname( __DIR__ ), // WordPress root (contains wp-load.php)
	'rate_limit'      => 120,
	'rate_window'     => 60,
	'max_body_bytes'  => 65536,
	'allowed_origins' => array( 'imotigreece.com', 'www.imotigreece.com', 'claude.ai', 'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'www.perplexity.ai', 'localhost', '127.0.0.1' ),
);
