<?php
/**
 * Minimal EPUB 3 writer (with an EPUB 2 toc.ncx so older readers and the CrossPoint firmware get a
 * table of contents too). Built for small e-ink readers: one short page per file, large text, no
 * images or fonts.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * EPUB writer.
 */
class TMMT_OPDS_Epub {

	/**
	 * Builds the EPUB.
	 *
	 * @param array  $book       Book from TMMT_OPDS_Reports::build().
	 * @param string $identifier dc:identifier, contains the version so readers treat a new version as a new book.
	 * @param int    $modified   Unix time of the version.
	 * @return string|WP_Error EPUB bytes.
	 */
	public static function build( $book, $identifier, $modified ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'tmmt_no_zip', __( 'The PHP zip extension is missing on this server.', 'tm-meeting-tools' ) );
		}
		// Not wp_tempnam(): it lives in wp-admin/includes and is not loaded on REST requests.
		$path = tempnam( get_temp_dir(), 'tmmt-epub' );
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'tmmt_zip', __( 'Could not create the EPUB.', 'tm-meeting-tools' ) );
		}
		// The EPUB spec requires "mimetype" as the very first entry, uncompressed and without a newline;
		// readers sniff the first bytes of the file for it.
		$zip->addFromString( 'mimetype', 'application/epub+zip' );
		$zip->setCompressionName( 'mimetype', ZipArchive::CM_STORE );
		$zip->addFromString( 'META-INF/container.xml', self::container() );

		$lang  = $book['language'] ? $book['language'] : 'en';
		$pages = array();
		foreach ( $book['pages'] as $n => $page ) {
			$file    = sprintf( 'page-%02d.xhtml', $n + 1 );
			$pages[] = array(
				'file'    => $file,
				'heading' => $page['heading'],
			);
			$zip->addFromString( 'OEBPS/' . $file, self::page( $page, $lang ) );
		}
		$zip->addFromString( 'OEBPS/content.opf', self::opf( $book, $identifier, $modified, $pages, $lang ) );
		$zip->addFromString( 'OEBPS/nav.xhtml', self::nav( $book, $pages, $lang ) );
		$zip->addFromString( 'OEBPS/toc.ncx', self::ncx( $book, $identifier, $pages ) );
		$zip->addFromString( 'OEBPS/style.css', self::css() );
		$zip->close();
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		wp_delete_file( $path );
		return false === $data ? new WP_Error( 'tmmt_zip', __( 'Could not create the EPUB.', 'tm-meeting-tools' ) ) : $data;
	}

	/**
	 * Escapes text for XML. Not esc_html(): its HTML entities (&nbsp; and the like) are not valid in
	 * XHTML/XML. Control characters that XML 1.0 forbids are removed, or the reader rejects the file.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function x( $s ) {
		$s = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $s );
		return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Text with line breaks kept.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function lines( $s ) {
		return implode( '<br/>', array_map( array( __CLASS__, 'x' ), explode( "\n", str_replace( "\r", '', $s ) ) ) );
	}

	/**
	 * One page.
	 *
	 * @param array  $page Heading and blocks.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function page( $page, $lang ) {
		$body = '<h1>' . self::x( $page['heading'] ) . '</h1>';
		foreach ( $page['blocks'] as $b ) {
			$body .= '<p>' . ( isset( $b['b'] ) ? '<strong>' . self::x( $b['b'] ) . '</strong>' : '' ) . ( isset( $b['b'], $b['t'] ) ? '<br/>' : '' ) . ( isset( $b['t'] ) ? self::lines( $b['t'] ) : '' ) . '</p>';
		}
		return self::xhtml( $page['heading'], $body, $lang );
	}

	/**
	 * XHTML document.
	 *
	 * @param string $title Title.
	 * @param string $body  Body markup (escaped).
	 * @param string $lang  Language.
	 * @param string $extra Extra html attributes.
	 * @return string
	 */
	private static function xhtml( $title, $body, $lang, $extra = '' ) {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<!DOCTYPE html>\n"
			. '<html xmlns="http://www.w3.org/1999/xhtml"' . $extra . ' xml:lang="' . self::x( $lang ) . '" lang="' . self::x( $lang ) . '">'
			. '<head><meta charset="UTF-8"/><title>' . self::x( $title ) . '</title><link rel="stylesheet" type="text/css" href="style.css"/></head>'
			. '<body>' . $body . "</body></html>\n";
	}

	/**
	 * META-INF/container.xml.
	 *
	 * @return string
	 */
	private static function container() {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
			. '<rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>'
			. "</rootfiles></container>\n";
	}

	/**
	 * Package document.
	 *
	 * @param array  $book       Book.
	 * @param string $identifier Identifier.
	 * @param int    $modified   Unix time.
	 * @param array  $pages      file, heading.
	 * @param string $lang       Language.
	 * @return string
	 */
	private static function opf( $book, $identifier, $modified, $pages, $lang ) {
		$manifest = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
			. '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>'
			. '<item id="css" href="style.css" media-type="text/css"/>';
		$spine    = '';
		foreach ( $pages as $n => $p ) {
			$manifest .= '<item id="p' . ( $n + 1 ) . '" href="' . $p['file'] . '" media-type="application/xhtml+xml"/>';
			$spine    .= '<itemref idref="p' . ( $n + 1 ) . '"/>';
		}
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid" xml:lang="' . self::x( $lang ) . '">'
			. '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
			. '<dc:identifier id="uid">' . self::x( $identifier ) . '</dc:identifier>'
			. '<dc:title>' . self::x( $book['title'] ) . '</dc:title>'
			. '<dc:creator>' . self::x( $book['author'] ) . '</dc:creator>'
			. '<dc:language>' . self::x( $lang ) . '</dc:language>'
			. '<meta property="dcterms:modified">' . gmdate( 'Y-m-d\TH:i:s\Z', $modified ) . '</meta>'
			. '</metadata>'
			. '<manifest>' . $manifest . '</manifest>'
			. '<spine toc="ncx">' . $spine . "</spine></package>\n";
	}

	/**
	 * EPUB 3 navigation document.
	 *
	 * @param array  $book  Book.
	 * @param array  $pages file, heading.
	 * @param string $lang  Language.
	 * @return string
	 */
	private static function nav( $book, $pages, $lang ) {
		$li = '';
		foreach ( $pages as $p ) {
			$li .= '<li><a href="' . $p['file'] . '">' . self::x( $p['heading'] ) . '</a></li>';
		}
		return self::xhtml( $book['title'], '<nav epub:type="toc" id="toc"><h1>' . self::x( $book['title'] ) . '</h1><ol>' . $li . '</ol></nav>', $lang, ' xmlns:epub="http://www.idpf.org/2007/ops"' );
	}

	/**
	 * EPUB 2 table of contents.
	 *
	 * @param array  $book       Book.
	 * @param string $identifier Identifier.
	 * @param array  $pages      file, heading.
	 * @return string
	 */
	private static function ncx( $book, $identifier, $pages ) {
		$points = '';
		foreach ( $pages as $n => $p ) {
			$points .= '<navPoint id="n' . ( $n + 1 ) . '" playOrder="' . ( $n + 1 ) . '"><navLabel><text>' . self::x( $p['heading'] ) . '</text></navLabel><content src="' . $p['file'] . '"/></navPoint>';
		}
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><head>'
			. '<meta name="dtb:uid" content="' . self::x( $identifier ) . '"/><meta name="dtb:depth" content="1"/>'
			. '<meta name="dtb:totalPageCount" content="0"/><meta name="dtb:maxPageNumber" content="0"/></head>'
			. '<docTitle><text>' . self::x( $book['title'] ) . '</text></docTitle>'
			. '<navMap>' . $points . "</navMap></ncx>\n";
	}

	/**
	 * Large text, one glance per page; no fonts or images (the e-ink reader has very little RAM).
	 *
	 * @return string
	 */
	private static function css() {
		return "body { font-size: 1.3em; line-height: 1.4; margin: 0.5em; }\n"
			. "h1 { font-size: 1.5em; margin: 0 0 0.6em 0; }\n"
			. "p { margin: 0 0 0.8em 0; text-indent: 0; }\n"
			. "ol { padding-left: 1.2em; }\n";
	}
}
