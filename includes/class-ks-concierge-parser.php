<?php
/**
 * Data-source parsing for Kashiwazaki SEO Concierge: sitemap.xml, llms.txt
 * (lightweight Markdown subset) and per-URL metadata extraction.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_Parser
 */
class Ks_Concierge_Parser {

	/**
	 * Longest description kept from an llms.txt line, in characters.
	 */
	const SUMMARY_MAX_CHARS = 300;

	/**
	 * Longest text kept for a page this plugin fetched itself, in characters.
	 *
	 * Longer than an llms.txt description because it has to carry the facts a
	 * visitor asks about (a price, a size limit, opening hours), and those sit in
	 * the body, after whatever the page opens with.
	 */
	const PAGE_TEXT_MAX_CHARS = 600;

	/**
	 * Upper bound for any single external fetch, in bytes.
	 *
	 * wp_remote_retrieve_body() materialises the whole response in PHP memory, so
	 * one oversized entry in a source list (an uploaded video, a large PDF) would
	 * otherwise exhaust the worker mid-crawl and abort the whole drain session.
	 */
	const MAX_FETCH_BYTES = 2097152;

	/**
	 * Response content types accepted as parseable HTML.
	 *
	 * A source list can point at an attachment permalink that redirects to the
	 * media file itself: the fetch then succeeds with 200 and a JPEG body, which
	 * carries no title and no description and yields an empty embedding input.
	 */
	const HTML_CONTENT_TYPES = array( 'text/html', 'application/xhtml+xml' );

	/**
	 * Set when the last fetch came back at exactly the size cap.
	 *
	 * The HTTP transport truncates silently at limit_response_size, and a
	 * line-oriented source (llms.txt) then parses cleanly from the surviving
	 * prefix — so the caller would treat a partial list as the complete one and
	 * conclude that every URL past the cut had been removed from the site.
	 *
	 * @var bool
	 */
	public $fetch_truncated = false;

	/**
	 * Set when the last fetch_page_meta() call refused a non-HTML response.
	 *
	 * Distinct from a fetch failure: the URL is reachable, it simply is not a
	 * page. The caller must not treat it as a broken link (that would delete the
	 * page's stored vector) and the operator needs to be told which of the two
	 * happened, because the remedy differs.
	 *
	 * @var bool
	 */
	public $last_meta_not_html = false;

	/**
	 * Clip a summary to SUMMARY_MAX_CHARS characters (multibyte-safe).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected function clip( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, self::SUMMARY_MAX_CHARS );
		}
		return substr( $text, 0, self::SUMMARY_MAX_CHARS );
	}

	/**
	 * Shorten page text without leaving a half-finished statement at the end.
	 *
	 * The result is read by the answer AI as fact. Cutting at an exact character
	 * count can turn "2,000円" into "2,0", so the text ends at the last complete
	 * sentence when there is one in the second half, and is marked as cut short
	 * otherwise.
	 *
	 * @param string $text Text.
	 * @param int    $max  Longest result, in characters (the mark not included).
	 * @return string
	 */
	public static function shorten( $text, $max ) {
		$text = trim( (string) $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		if ( preg_match( '/^.*(?:[。！？]|[.!?](?=\s))/us', $cut, $m ) && mb_strlen( $m[0] ) >= $max / 2 ) {
			return $m[0];
		}
		return rtrim( $cut ) . '…';
	}

	/**
	 * Whether the last parse_sitemap() call could not fetch every part (e.g. a
	 * child sitemap in an index failed). Used to suppress reconciliation so a
	 * partial fetch does not deactivate pages from the missing part.
	 *
	 * @var bool
	 */
	public $sitemap_incomplete = false;

	/**
	 * Parse a sitemap.xml URL into a list of entries.
	 *
	 * Supports sitemap index files (one level of nesting).
	 *
	 * @param string $url Sitemap URL.
	 * @return array<int,array{url:string,lastmod:?string}>
	 */
	public function parse_sitemap( $url ) {
		$this->sitemap_incomplete = false;
		$this->fetch_truncated    = false;
		$entries                  = array();
		$xml                      = $this->fetch_xml( $url );
		if ( null === $xml ) {
			$this->sitemap_incomplete = true;
			return $entries;
		}

		if ( isset( $xml->sitemap ) ) {
			foreach ( $xml->sitemap as $sitemap ) {
				$loc = isset( $sitemap->loc ) ? esc_url_raw( trim( (string) $sitemap->loc ) ) : '';
				if ( '' === $loc ) {
					continue;
				}
				$child = $this->fetch_xml( $loc );
				if ( null === $child ) {
					// A child sitemap failed to load; the collection is partial.
					$this->sitemap_incomplete = true;
					continue;
				}
				if ( isset( $child->sitemap ) ) {
					// A nested index (an index inside an index) is outside the
					// protocol and is not descended into. Its URLs are unknown, so
					// the collection is partial: flagging it keeps reconcile_removed()
					// from treating those pages as deleted.
					$this->sitemap_incomplete = true;
					continue;
				}
				$entries = array_merge( $entries, $this->extract_urlset( $child ) );
			}
			return $this->dedupe( $entries );
		}

		return $this->dedupe( $this->extract_urlset( $xml ) );
	}

	/**
	 * Extract <url> entries from a urlset SimpleXML node.
	 *
	 * @param SimpleXMLElement $xml Parsed XML.
	 * @return array<int,array{url:string,lastmod:?string}>
	 */
	protected function extract_urlset( $xml ) {
		$entries = array();
		if ( ! isset( $xml->url ) ) {
			return $entries;
		}
		foreach ( $xml->url as $node ) {
			$loc = isset( $node->loc ) ? esc_url_raw( trim( (string) $node->loc ) ) : '';
			if ( '' === $loc ) {
				continue;
			}
			$lastmod = isset( $node->lastmod ) ? $this->normalize_date( (string) $node->lastmod ) : null;
			$entries[] = array(
				'url'     => $loc,
				'lastmod' => $lastmod,
			);
		}
		return $entries;
	}

	/**
	 * Parse an llms.txt file (Markdown subset: H1 title, H2 sections, links with
	 * optional descriptions). Entries without a description come back with an
	 * empty summary so the indexer fetches the page itself; descriptions are
	 * clipped to SUMMARY_MAX_CHARS.
	 *
	 * @param string $url llms.txt URL.
	 * @return array<int,array{url:string,title:string,summary:string}>
	 */
	public function parse_llms_txt( $url ) {
		$this->fetch_truncated = false;
		$body                  = $this->fetch_body( $url );
		if ( '' === $body ) {
			return array();
		}
		$entries = array();
		$section = '';
		$lines   = preg_split( '/\r\n|\r|\n/', $body );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^##\s+(.*)$/', $line, $m ) ) {
				$section = trim( $m[1] );
				continue;
			}
			// Markdown link list item: - [Title](URL): description. The spec shows
			// a colon before the notes, but files in the wild also use a dash, so
			// any of : - – — is skipped as the separator.
			if ( preg_match( '/\[([^\]]+)\]\(([^)]+)\)\s*(?:[:\-\x{2013}\x{2014}]\s*)?(.*)$/u', $line, $m ) ) {
				$title = trim( $m[1] );
				// A relative link ("/price/") is resolved against the llms.txt URL the
				// administrator configured, then goes through the same safety gate
				// as an absolute one. Before this, such lines were dropped silently.
				$loc   = esc_url_raw( WP_Http::make_absolute_url( trim( $m[2] ), $url ) );
				// Same length cap as the page-body excerpt: the description goes
				// straight into the embedding input, which has a token limit.
				$desc  = $this->clip( trim( $m[3] ) );
				// The file is fetched from a URL the administrator configured, but
				// its contents are not under this site's control. Every listed URL
				// is later probed by the reachability check, so an entry pointing
				// at a loopback or private address would turn that check into an
				// internal port scanner. Same gate as the file fetch itself.
				if ( '' === $loc || ! $this->is_safe_url( $loc ) ) {
					continue;
				}
				// The section heading only qualifies a real description. It is not
				// a substitute for one: an entry without a description is left with
				// an empty summary so the indexer fetches the page's own meta
				// (discovery treats "title and summary present" as "content
				// supplied by llms.txt" and skips that fetch).
				$summary = ( '' !== $section && '' !== $desc ) ? $section . ' — ' . $desc : $desc;
				$entries[] = array(
					'url'     => $loc,
					'title'   => $title,
					'summary' => $summary,
				);
			}
		}
		return $entries;
	}

	/**
	 * Fetch and extract title/summary from a page URL.
	 *
	 * @param string $url Page URL.
	 * @return array{title:string,summary:string}|null Null on fetch failure.
	 */
	public function fetch_page_meta( $url ) {
		$this->last_meta_not_html = false;
		if ( ! $this->is_safe_url( $url ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'            => 15,
				// Same budget as the reachability probe: a page behind three hops
				// (http→https→canonical) must not be indexed as broken.
				'redirection'        => 5,
				'reject_unsafe_urls' => true,
				'limit_response_size' => self::MAX_FETCH_BYTES,
				'user-agent'         => 'Kashiwazaki SEO Concierge/' . KS_CONCIERGE_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		// Only parse what is actually a page. A source list may hold an attachment
		// permalink that redirects to the media file, and the fetch then succeeds
		// with a binary body: parsed as HTML it produces no title and no summary,
		// and the caller would hand that empty string to the embedding API.
		if ( ! self::is_html_response( $response ) ) {
			$this->last_meta_not_html = true;
			return null;
		}
		$html = self::to_utf8( wp_remote_retrieve_body( $response ) );
		if ( '' === $html ) {
			return null;
		}
		$title = '';
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
			$title = wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		$summary = '';
		if ( preg_match( '/<meta[^>]+name=["\']description["\'][^>]+content=["\'](.*?)["\']/is', $html, $m ) ) {
			$summary = wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		// The description alone is not enough: it is written to attract a click and
		// rarely states the price or the limit a visitor asks about. Keep it in
		// front, since it is the best short account of the page, and follow it with
		// the body unless the body already contains it.
		$summary = trim( $summary );
		$excerpt = $this->extract_text_excerpt( $html );
		if ( '' === $summary || false !== strpos( $excerpt, $summary ) ) {
			$summary = $excerpt;
		} elseif ( '' !== $excerpt ) {
			$summary .= ' ' . $excerpt;
		}
		return array(
			'title'   => trim( $title ),
			'summary' => self::shorten( $summary, self::PAGE_TEXT_MAX_CHARS ),
		);
	}

	/**
	 * Cut out the part of a page between an element's first opening tag and its
	 * last closing tag.
	 *
	 * @param string $html Page HTML.
	 * @param string $tag  Element name.
	 * @return string Inner HTML, or '' when the element is not there.
	 */
	protected function element_region( $html, $tag ) {
		if ( ! preg_match( '/<' . $tag . '\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$start = $m[0][1] + strlen( $m[0][0] );
		$end   = strripos( $html, '</' . $tag );
		// A fetch cut off at the size cap has no closing tag: take what is there.
		return ( false !== $end && $end > $start ) ? substr( $html, $start, $end - $start ) : substr( $html, $start );
	}

	/**
	 * Build a short plain-text excerpt of what a page says.
	 *
	 * Reads the main content rather than the whole document: taken from the top,
	 * the excerpt was spent on the <title>, the site name and the menu, which are
	 * the same on every page, before reaching a single sentence of the page.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	protected function extract_text_excerpt( $html ) {
		// Every preg_* below can return null/false rather than a string: /s with a
		// lazy quantifier exceeds pcre.backtrack_limit on a long body, and /u fails
		// outright on bytes that are not valid UTF-8. Casting such a result to
		// string silently produces '' — which is exactly the empty embedding input
		// this method must never emit. Bail out instead, so the caller can tell the
		// difference between "no text" and "extraction failed".
		$stripped = preg_replace( '/<script\b[^>]*>.*?<\/script>/is', ' ', $html );
		if ( null === $stripped ) {
			return '';
		}
		$stripped = preg_replace( '/<style\b[^>]*>.*?<\/style>/is', ' ', $stripped );
		if ( null === $stripped ) {
			return '';
		}
		// Not shown to the reader: a "please enable JavaScript" line, unused
		// markup, the names of icons. A <form> stays, because some sites wrap the
		// whole page in one.
		foreach ( array( 'noscript', 'template', 'svg' ) as $hidden_tag ) {
			$without  = preg_replace( '/<' . $hidden_tag . '\b[^>]*>.*?<\/' . $hidden_tag . '>/is', ' ', $stripped );
			$stripped = ( null === $without ) ? $stripped : $without;
		}
		// Inside <main> or <article> an <aside> is usually a note belonging to the
		// text; outside them it is the sidebar. The <header> there repeats the page
		// title, which is stored separately.
		$regions = array(
			'main'    => array( 'nav', 'header', 'footer' ),
			'article' => array( 'nav', 'header', 'footer' ),
			'body'    => array( 'nav', 'header', 'footer', 'aside' ),
		);
		foreach ( $regions as $tag => $chrome ) {
			$region = $this->element_region( $stripped, $tag );
			foreach ( $chrome as $chrome_tag ) {
				$without = preg_replace( '/<' . $chrome_tag . '\b[^>]*>.*?<\/' . $chrome_tag . '>/is', ' ', $region );
				$region  = ( null === $without ) ? $region : $without;
			}
			$text = self::plain_text( $region );
			if ( '' !== $text ) {
				return self::shorten( $text, self::PAGE_TEXT_MAX_CHARS );
			}
		}
		// No recognisable structure, or everything sat in the parts left out.
		return self::shorten( self::plain_text( $stripped ), self::PAGE_TEXT_MAX_CHARS );
	}

	/**
	 * Turn an HTML fragment into one line of readable text.
	 *
	 * @param string $html HTML fragment.
	 * @return string '' when the bytes are not valid UTF-8 even after normalisation.
	 */
	protected static function plain_text( $html ) {
		// Tags are removed without leaving a gap, so neighbouring blocks and table
		// cells would run together ("2,000円10キロまで").
		$spaced = preg_replace( '/<(?:br|hr|\/(?:p|div|li|dt|dd|h[1-6]|tr|td|th|caption|section|article|blockquote|figcaption|pre|title|option))\b[^>]*>/i', ' $0', (string) $html );
		// Entities are decoded after the tags are gone: the other way round, an
		// escaped "&lt;b&gt;" would turn into a tag and be removed with its text.
		$text = html_entity_decode( wp_strip_all_tags( null === $spaced ? $html : $spaced ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Fetch a URL body as a string.
	 *
	 * @param string $url URL.
	 * @return string Empty string on failure.
	 */
	protected function fetch_body( $url ) {
		if ( ! $this->is_safe_url( $url ) ) {
			return '';
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'            => 15,
				'redirection'        => 5, // Same budget as fetch_page_meta() and the reachability probe.
				'reject_unsafe_urls' => true,
				'limit_response_size' => self::MAX_FETCH_BYTES,
				'user-agent'         => 'Kashiwazaki SEO Concierge/' . KS_CONCIERGE_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return '';
		}
		$raw = (string) wp_remote_retrieve_body( $response );
		// A body sitting exactly on the cap was almost certainly cut short. Record
		// it so the caller can refuse to treat a partial source as authoritative.
		if ( strlen( $raw ) >= self::MAX_FETCH_BYTES ) {
			$this->fetch_truncated = true;
		}
		// Normalised here rather than at each call site: parse_llms_txt() matches
		// with /u, and simplexml_load_string() rejects a declared-UTF-8 document
		// that carries invalid bytes. A source served as Shift_JIS would otherwise
		// parse to zero entries with no error anywhere.
		return self::to_utf8( $raw );
	}

	/**
	 * Fetch and parse a URL as XML.
	 *
	 * @param string $url URL.
	 * @return SimpleXMLElement|null
	 */
	protected function fetch_xml( $url ) {
		$body = $this->fetch_body( $url );
		if ( '' === $body ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return ( false === $xml ) ? null : $xml;
	}

	/**
	 * Whether a fetched response declares a content type this parser can read.
	 *
	 * A missing Content-Type is accepted: some hosts omit it for real pages, and
	 * the downstream extraction already refuses unusable bodies.
	 *
	 * @param array|WP_Error $response wp_remote_* response.
	 * @return bool
	 */
	protected static function is_html_response( $response ) {
		$ctype = (string) wp_remote_retrieve_header( $response, 'content-type' );
		if ( '' === $ctype ) {
			return true;
		}
		// A response can carry the header twice (proxies, some CDNs); the transport
		// joins repeats with a comma, so compare only the first value. Parameters
		// ("text/html; charset=UTF-8") are stripped as well.
		$first = (string) strtok( $ctype, ',' );
		$mime  = strtolower( trim( (string) strtok( $first, ';' ) ) );
		return in_array( $mime, self::HTML_CONTENT_TYPES, true );
	}

	/**
	 * Best-effort conversion of a fetched body to valid UTF-8.
	 *
	 * Legacy Japanese encodings (Shift_JIS, EUC-JP) are still common, and every
	 * /u regex in this class fails on them, so a perfectly ordinary page would
	 * otherwise yield an empty excerpt. Returns '' when the bytes cannot be made
	 * valid, which the callers treat as "no usable text".
	 *
	 * @param string $body Raw response body.
	 * @return string
	 */
	protected static function to_utf8( $body ) {
		$body = (string) $body;
		if ( '' === $body ) {
			return '';
		}
		if ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( $body, 'UTF-8' ) ) {
			return $body;
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$from = function_exists( 'mb_detect_encoding' )
				? mb_detect_encoding( $body, array( 'UTF-8', 'SJIS-win', 'eucJP-win', 'ISO-8859-1' ), true )
				: false;
			if ( false !== $from ) {
				$converted = mb_convert_encoding( $body, 'UTF-8', $from );
				if ( is_string( $converted ) && '' !== $converted ) {
					return $converted;
				}
			}
		}
		// No mbstring (or undetectable): drop the invalid sequences so the /u
		// regexes downstream operate on a valid, if lossy, string.
		return (string) wp_check_invalid_utf8( $body, true );
	}

	/**
	 * Guard against SSRF: only allow http(s) URLs that do not resolve to
	 * private, loopback or reserved IP ranges.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected function is_safe_url( $url ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( empty( $host ) ) {
			return false;
		}
		/**
		 * Filter whether a data-source URL host is allowed to be fetched.
		 *
		 * @param bool   $allowed Whether the host is allowed.
		 * @param string $host    Host name.
		 */
		if ( false === apply_filters( 'ks_concierge_allow_fetch_host', true, $host ) ) {
			return false;
		}
		// Always allow the site's own host, so the plugin can index its own
		// sitemap/llms.txt on localhost, staging or intranet installs even when
		// that host resolves to a private/loopback address.
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! empty( $site_host ) && strtolower( $host ) === strtolower( $site_host ) ) {
			return true;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		// gethostbyname returns the input unchanged on resolution failure.
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Normalize a date string to MySQL DATETIME (UTC) or null.
	 *
	 * @param string $value Date string.
	 * @return string|null
	 */
	protected function normalize_date( $value ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$ts = strtotime( $value );
		if ( false === $ts ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Deduplicate entries by URL, keeping the first lastmod seen.
	 *
	 * @param array<int,array{url:string,lastmod:?string}> $entries Entries.
	 * @return array<int,array{url:string,lastmod:?string}>
	 */
	protected function dedupe( $entries ) {
		$seen = array();
		$out  = array();
		foreach ( $entries as $entry ) {
			if ( isset( $seen[ $entry['url'] ] ) ) {
				continue;
			}
			$seen[ $entry['url'] ] = true;
			$out[]                 = $entry;
		}
		return $out;
	}
}
