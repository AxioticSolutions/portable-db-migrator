<?php
/**
 * Admin UI and secure action handlers.
 *
 * Every action requires the `manage_options` capability and a valid nonce.
 * Backups are never exposed directly over HTTP — downloads stream through an
 * authenticated admin-post handler.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PDM_Admin {

	const CAP = 'manage_options';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PDM_PLUGIN_FILE ), array( $this, 'add_action_links' ) );

		add_action( 'admin_post_pdm_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_pdm_import', array( $this, 'handle_import' ) );
		add_action( 'admin_post_pdm_download', array( $this, 'handle_download' ) );
		add_action( 'admin_post_pdm_delete', array( $this, 'handle_delete' ) );
	}

	/**
	 * Add the settings page under Tools.
	 */
	public function register_menu() {
		add_management_page(
			__( 'Portable DB Migrator', 'portable-db-migrator' ),
			__( 'DB Migrator', 'portable-db-migrator' ),
			self::CAP,
			PDM_PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Add settings action link to the Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function add_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( $this->page_url() ) . '">' . __( 'Settings', 'portable-db-migrator' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * URL of the settings page.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	protected function page_url( $args = array() ) {
		return add_query_arg(
			array_merge( array( 'page' => PDM_PAGE_SLUG ), $args ),
			admin_url( 'tools.php' )
		);
	}

	/** Guard: capability + (for POST/GET actions) nonce already checked by caller. */
	protected function require_cap() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'portable-db-migrator' ) );
		}
	}

	/* --------------------------------------------------------------------- */
	/* Action handlers                                                        */
	/* --------------------------------------------------------------------- */

	/**
	 * Create a new dump.
	 */
	public function handle_export() {
		$this->require_cap();
		check_admin_referer( 'pdm_export' );

		$exporter = new PDM_Exporter();
		$result   = $exporter->export();

		if ( is_wp_error( $result ) ) {
			$this->redirect_notice( 'error', $result->get_error_message() );
		}

		$this->redirect_notice(
			'success',
			sprintf(
				/* translators: %s: file name. */
				__( 'Database exported to %s.', 'portable-db-migrator' ),
				basename( $result )
			)
		);
	}

	/**
	 * Import from an uploaded file or an existing backup.
	 */
	public function handle_import() {
		$this->require_cap();
		check_admin_referer( 'pdm_import' );

		$rewrite_guids = ! empty( $_POST['pdm_rewrite_guids'] );
		$path          = '';

		// Option A: a file was uploaded.
		if ( ! empty( $_FILES['pdm_file']['name'] ) ) {
			$path = $this->receive_upload();
			if ( is_wp_error( $path ) ) {
				$this->redirect_notice( 'error', $path->get_error_message() );
			}
		} elseif ( ! empty( $_POST['pdm_existing'] ) ) {
			// Option B: an existing backup was selected.
			$path = PDM_Filesystem::safe_path( sanitize_file_name( wp_unslash( $_POST['pdm_existing'] ) ) );
			if ( ! $path ) {
				$this->redirect_notice( 'error', __( 'Selected backup not found.', 'portable-db-migrator' ) );
			}
		} else {
			$this->redirect_notice( 'error', __( 'Please upload a .sql or .zip file or choose an existing backup.', 'portable-db-migrator' ) );
		}

		$importer = new PDM_Importer();
		$result   = $importer->import( $path, $rewrite_guids );

		if ( is_wp_error( $result ) ) {
			$this->redirect_notice( 'error', $result->get_error_message() );
		}

		// Enforce "only one dump": the imported file becomes the single backup.
		PDM_Filesystem::purge_dumps( $path );

		$this->redirect_notice(
			'success',
			sprintf(
				/* translators: %d: number of SQL statements executed. */
				__( 'Import complete. %d statements executed and URLs/paths rewritten.', 'portable-db-migrator' ),
				$importer->statements
			)
		);
	}

	/**
	 * Validate and store an uploaded .sql file in the protected backup dir.
	 *
	 * @return string|WP_Error Path or error.
	 */
	protected function receive_upload() {
		$file = $_FILES['pdm_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== $file['error'] ) {
			return new WP_Error( 'pdm_upload', __( 'File upload failed.', 'portable-db-migrator' ) );
		}

		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'pdm_upload', __( 'Invalid upload.', 'portable-db-migrator' ) );
		}

		$name = sanitize_file_name( $file['name'] );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'sql', 'zip' ), true ) ) {
			return new WP_Error( 'pdm_upload', __( 'Only .sql or .zip files are allowed.', 'portable-db-migrator' ) );
		}

		$dir = PDM_Filesystem::ensure_backup_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		// Store under an unguessable name, preserving the uploaded extension.
		$dest = $dir . 'pdm-uploaded-' . gmdate( 'Ymd-His' ) . '-' . substr( md5( $name . wp_rand() ), 0, 8 ) . '.' . $ext;

		if ( ! @move_uploaded_file( $file['tmp_name'], $dest ) ) { // phpcs:ignore
			return new WP_Error( 'pdm_upload', __( 'Could not store the uploaded file.', 'portable-db-migrator' ) );
		}

		return $dest;
	}

	/**
	 * Stream a backup file for download (authenticated).
	 */
	public function handle_download() {
		$this->require_cap();

		$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		check_admin_referer( 'pdm_download_' . $file );

		$path = PDM_Filesystem::safe_path( $file );
		if ( ! $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'portable-db-migrator' ) );
		}

		$mime = ( 'zip' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) ? 'application/zip' : 'application/sql';

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );

		// Stream in chunks to keep memory flat.
		$fh = fopen( $path, 'rb' ); // phpcs:ignore
		while ( ! feof( $fh ) ) {
			echo fread( $fh, 1048576 ); // phpcs:ignore
			flush();
		}
		fclose( $fh );
		exit;
	}

	/**
	 * Delete a backup file.
	 */
	public function handle_delete() {
		$this->require_cap();

		$file = isset( $_POST['file'] ) ? sanitize_file_name( wp_unslash( $_POST['file'] ) ) : '';
		check_admin_referer( 'pdm_delete_' . $file );

		$path = PDM_Filesystem::safe_path( $file );
		if ( $path && file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore
			$this->redirect_notice( 'success', __( 'Backup deleted.', 'portable-db-migrator' ) );
		}

		$this->redirect_notice( 'error', __( 'Backup not found.', 'portable-db-migrator' ) );
	}

	/**
	 * Redirect back to the settings page with a notice and exit.
	 *
	 * @param string $type    success|error.
	 * @param string $message Message text.
	 */
	protected function redirect_notice( $type, $message ) {
		$url = $this->page_url(
			array(
				'pdm_notice' => $type,
				'pdm_msg'    => rawurlencode( $message ),
			)
		);
		wp_safe_redirect( $url );
		exit;
	}

	/* --------------------------------------------------------------------- */
	/* Page rendering                                                         */
	/* --------------------------------------------------------------------- */

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		$this->require_cap();

		$backups = PDM_Filesystem::list_backups();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Portable DB Migrator', 'portable-db-migrator' ); ?></h1>

			<?php $this->render_notice(); ?>

			<div class="notice notice-warning inline" style="padding:12px 14px;">
				<p style="margin:0;">
					<strong><?php esc_html_e( 'Heads up:', 'portable-db-migrator' ); ?></strong>
					<?php esc_html_e( 'Importing overwrites your current database. Always export a fresh backup first. Database dumps are stored in a protected folder and can only be downloaded by administrators.', 'portable-db-migrator' ); ?>
				</p>
			</div>

			<div class="card" style="max-width:none;margin-top:16px;">
				<h2><?php esc_html_e( '1. Export database', 'portable-db-migrator' ); ?></h2>
				<p><?php esc_html_e( 'Create a portable, compressed (.zip) dump of this site\'s database. Transient cache rows are skipped automatically. Only one dump is kept — exporting replaces the previous one.', 'portable-db-migrator' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="pdm_export" />
					<?php wp_nonce_field( 'pdm_export' ); ?>
					<?php submit_button( __( 'Export database now', 'portable-db-migrator' ), 'primary', 'submit', false ); ?>
				</form>
			</div>

			<div class="card" style="max-width:none;margin-top:16px;">
				<h2><?php esc_html_e( '2. Import database', 'portable-db-migrator' ); ?></h2>
				<p><?php esc_html_e( 'Upload a .sql or .zip dump from another site (or pick the existing backup below). URLs, file paths and the table prefix are rewritten automatically and safely. The imported file becomes the single stored backup.', 'portable-db-migrator' ); ?></p>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'This will overwrite the current database. Continue?', 'portable-db-migrator' ) ); ?>');">
					<input type="hidden" name="action" value="pdm_import" />
					<?php wp_nonce_field( 'pdm_import' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="pdm_file"><?php esc_html_e( 'Upload .sql or .zip file', 'portable-db-migrator' ); ?></label></th>
							<td><input type="file" id="pdm_file" name="pdm_file" accept=".sql,.zip" /></td>
						</tr>
						<?php if ( ! empty( $backups ) ) : ?>
						<tr>
							<th scope="row"><label for="pdm_existing"><?php esc_html_e( 'or choose existing backup', 'portable-db-migrator' ); ?></label></th>
							<td>
								<select id="pdm_existing" name="pdm_existing">
									<option value=""><?php esc_html_e( '— none —', 'portable-db-migrator' ); ?></option>
									<?php foreach ( $backups as $b ) : ?>
										<option value="<?php echo esc_attr( $b['name'] ); ?>"><?php echo esc_html( $b['name'] . ' (' . PDM_Filesystem::format_size( $b['size'] ) . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options', 'portable-db-migrator' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="pdm_rewrite_guids" value="1" />
									<?php esc_html_e( 'Also rewrite post GUIDs (not recommended — GUIDs are permanent feed identifiers).', 'portable-db-migrator' ); ?>
								</label>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Import database', 'portable-db-migrator' ), 'primary', 'submit', false ); ?>
				</form>
			</div>

			<div class="card" style="max-width:none;margin-top:16px;">
				<h2><?php esc_html_e( 'Existing backups', 'portable-db-migrator' ); ?></h2>
				<?php if ( empty( $backups ) ) : ?>
					<p><?php esc_html_e( 'No backups yet.', 'portable-db-migrator' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'File', 'portable-db-migrator' ); ?></th>
								<th><?php esc_html_e( 'Size', 'portable-db-migrator' ); ?></th>
								<th><?php esc_html_e( 'Created', 'portable-db-migrator' ); ?></th>
								<th><?php esc_html_e( 'Actions', 'portable-db-migrator' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $backups as $b ) : ?>
							<tr>
								<td><code><?php echo esc_html( $b['name'] ); ?></code></td>
								<td><?php echo esc_html( PDM_Filesystem::format_size( $b['size'] ) ); ?></td>
								<td><?php echo esc_html( wp_date( 'Y-m-d H:i', $b['mtime'] ) ); ?></td>
								<td>
									<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pdm_download&file=' . rawurlencode( $b['name'] ) ), 'pdm_download_' . $b['name'] ) ); ?>"><?php esc_html_e( 'Download', 'portable-db-migrator' ); ?></a>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this backup?', 'portable-db-migrator' ) ); ?>');">
										<input type="hidden" name="action" value="pdm_delete" />
										<input type="hidden" name="file" value="<?php echo esc_attr( $b['name'] ); ?>" />
										<?php wp_nonce_field( 'pdm_delete_' . $b['name'] ); ?>
										<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'portable-db-migrator' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: folder path. */
							__( 'Backups are stored in: %s', 'portable-db-migrator' ),
							PDM_Filesystem::backup_dir()
						)
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a redirect notice if present.
	 */
	protected function render_notice() {
		if ( empty( $_GET['pdm_notice'] ) ) {
			return;
		}
		$type  = 'error' === $_GET['pdm_notice'] ? 'error' : 'success';
		$msg   = isset( $_GET['pdm_msg'] ) ? sanitize_text_field( wp_unslash( rawurldecode( $_GET['pdm_msg'] ) ) ) : '';
		$class = 'success' === $type ? 'notice-success' : 'notice-error';
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $msg )
		);
	}
}
