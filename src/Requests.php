<?php
/**
 * Change requests: edits that a lock refused, kept for review.
 *
 * @package AryanX\Axle\BlockThemeOps
 */

namespace AryanX\Axle\BlockThemeOps;

defined( 'ABSPATH' ) || exit;

/**
 * When a lock refuses a save of a template or a template part, the edit is
 * not lost: it is kept here as a change request. Nothing is applied to the
 * site. A developer reviews the difference and can send it as a pull request.
 */
final class Requests implements Service {

	public const OPTION = 'block_theme_ops_requests';

	/**
	 * Key of the edit kept during this request, so the refusal can say so.
	 *
	 * @var string
	 */
	private string $kept = '';

	/**
	 * Hooks the capture of refused saves.
	 */
	public function register(): void {
		add_action( 'block_theme_ops_save_blocked', array( $this, 'capture' ), 10, 2 );
		add_filter( 'block_theme_ops_lock_message', array( $this, 'add_to_message' ), 5, 2 );
	}

	/**
	 * Keeps the edit of a refused REST save.
	 *
	 * @param mixed $key     Item key.
	 * @param mixed $request The request, a WP_REST_Request.
	 */
	public function capture( $key, $request ): void {
		$key = (string) $key;
		if ( ! $request instanceof \WP_REST_Request || ! self::is_request_key( $key ) ) {
			return;
		}

		// The lock refuses before the route checks who is asking, so only keep the edit of someone who could have saved it.
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		$content = $request->get_param( 'content' );
		if ( is_array( $content ) ) {
			$content = $content['raw'] ?? '';
		}
		if ( ! is_string( $content ) || '' === trim( $content ) || strlen( $content ) > self::max_size() ) {
			return;
		}

		/**
		 * Filters whether a refused save is kept as a change request.
		 *
		 * @param bool   $keep    Default true.
		 * @param string $key     Item key.
		 * @param string $content The content the person tried to save.
		 */
		if ( ! apply_filters( 'block_theme_ops_capture_request', true, $key, $content ) ) {
			return;
		}

		if ( null !== $this->add( $key, $content, get_current_user_id() ) ) {
			$this->kept = $key;
		}
	}

	/**
	 * Tells the person that their refused edit was kept for review.
	 *
	 * @param mixed $message Message so far.
	 * @param mixed $key     Item key.
	 * @return mixed
	 */
	public function add_to_message( $message, $key ) {
		if ( ! is_string( $message ) || '' === $this->kept || $this->kept !== $key ) {
			return $message;
		}

		return $message . ' ' . __( 'Your change was not applied. It was kept as a change request for a developer to review.', 'block-theme-ops' );
	}

	/**
	 * Stores one request. A person has one open request for an item: a newer one replaces it.
	 *
	 * @param string $key     Item key, templates/<slug> or parts/<slug>.
	 * @param string $content Template markup.
	 * @param int    $user_id Who asked.
	 * @return array|null The request, or null when the key is not one a request can be made for.
	 */
	public function add( string $key, string $content, int $user_id ): ?array {
		if ( ! self::is_request_key( $key ) ) {
			return null;
		}

		$all = array_values(
			array_filter(
				$this->all(),
				static function ( array $request ) use ( $key, $user_id ): bool {
					return ! ( $request['key'] === $key && (int) $request['user'] === $user_id );
				}
			)
		);

		$request = array(
			'id'      => strtolower( wp_generate_password( 12, false, false ) ),
			'key'     => $key,
			'user'    => $user_id,
			'time'    => time(),
			'content' => $content,
		);
		$all[]   = $request;

		/**
		 * Filters how many change requests are kept. The oldest go first.
		 *
		 * @param int $limit Default 20. Kept between 1 and 100.
		 */
		$limit = max( 1, min( 100, (int) apply_filters( 'block_theme_ops_request_limit', 20 ) ) );
		$all   = array_slice( $all, -$limit );

		update_option( self::OPTION, $all, false );

		/**
		 * Fires when a refused save is kept as a change request.
		 *
		 * @param array $request id, key, user, time and content.
		 */
		do_action( 'block_theme_ops_request_saved', $request );

		return $request;
	}

	/**
	 * Every open request, oldest first.
	 *
	 * @return array[]
	 */
	public function all(): array {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $request ) {
			if ( is_array( $request ) && isset( $request['id'], $request['key'], $request['content'] ) && self::is_request_key( (string) $request['key'] ) ) {
				$out[] = array(
					'id'      => (string) $request['id'],
					'key'     => (string) $request['key'],
					'user'    => (int) ( $request['user'] ?? 0 ),
					'time'    => (int) ( $request['time'] ?? 0 ),
					'content' => (string) $request['content'],
				);
			}
		}

		return $out;
	}

	/**
	 * One request.
	 *
	 * @param string $id Request ID.
	 * @return array|null
	 */
	public function get( string $id ): ?array {
		foreach ( $this->all() as $request ) {
			if ( $request['id'] === $id ) {
				return $request;
			}
		}

		return null;
	}

	/**
	 * Drops a request.
	 *
	 * @param string $id Request ID.
	 * @return bool Whether there was one.
	 */
	public function dismiss( string $id ): bool {
		$request = $this->get( $id );
		if ( null === $request ) {
			return false;
		}

		$rest = array_values(
			array_filter(
				$this->all(),
				static function ( array $other ) use ( $id ): bool {
					return $other['id'] !== $id;
				}
			)
		);
		update_option( self::OPTION, $rest, false );

		/**
		 * Fires when a change request is dismissed.
		 *
		 * @param array $request The request.
		 */
		do_action( 'block_theme_ops_request_dismissed', $request );

		return true;
	}

	/**
	 * Blanks the user ID of a person in every request, for the privacy eraser.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether anything changed.
	 */
	public function forget_user( int $user_id ): bool {
		$changed = false;
		$all     = $this->all();
		foreach ( $all as $i => $request ) {
			if ( $request['user'] === $user_id ) {
				$all[ $i ]['user'] = 0;
				$changed           = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $all, false );
		}

		return $changed;
	}

	/**
	 * Requests made by one person.
	 *
	 * @param int $user_id User ID.
	 * @return array[]
	 */
	public function for_user( int $user_id ): array {
		return array_values(
			array_filter(
				$this->all(),
				static function ( array $request ) use ( $user_id ): bool {
					return $request['user'] === $user_id;
				}
			)
		);
	}

	/**
	 * The item of the current theme a request is about, as the exporter reads it.
	 *
	 * @param array $request A request.
	 * @return array
	 */
	public function export_item( array $request ): array {
		$parts = explode( '/', $request['key'], 2 );
		$type  = 'parts' === $parts[0] ? Themes::TEMPLATE_PART : Themes::TEMPLATE;
		$slug  = $parts[1] ?? '';

		return array(
			'id'          => 0,
			'key'         => $request['key'],
			'type'        => $type,
			'slug'        => $slug,
			'path'        => '',
			'title'       => ucfirst( trim( str_replace( array( '-', '_' ), ' ', $slug ) ) ),
			'type_label'  => Drift::type_label( $type ),
			'status'      => 'requested',
			'author_name' => Drift::user_name( $request['user'] ),
			'modified'    => $request['time'],
			'content'     => $request['content'],
		);
	}

	/**
	 * Whether a key is one of a template or a template part.
	 *
	 * @param string $key Item key.
	 * @return bool
	 */
	public static function is_request_key( string $key ): bool {
		return (bool) preg_match( '#^(templates|parts)/([^/]+)$#', $key, $found ) && Themes::is_safe_slug( $found[2] );
	}

	/**
	 * The largest request, in bytes.
	 *
	 * @return int
	 */
	public static function max_size(): int {
		/**
		 * Filters the largest edit, in bytes, that is kept as a change request.
		 *
		 * @param int $bytes Default 256 KiB. Kept between 1 KiB and 2 MiB.
		 */
		return max( KB_IN_BYTES, min( 2 * MB_IN_BYTES, (int) apply_filters( 'block_theme_ops_request_max_size', 256 * KB_IN_BYTES ) ) );
	}
}
