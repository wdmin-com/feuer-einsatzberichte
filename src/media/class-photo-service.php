<?php
/**
 * Private originals and metadata-free public JPEG derivatives.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Media;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never puts an uploaded original into a public WordPress directory.
 */
final class Photo_Service {
	private const MAX_BYTES = 8388608;
	private const MAX_PIXELS = 12000000;
	private const MAX_PHOTOS = 20;

	/**
	 * Accepts one browser upload and creates a bounded public copy.
	 *
	 * @param int                  $report_id Editable report ID.
	 * @param array<string, mixed> $file One PHP upload entry.
	 * @return int|WP_Error Media row ID.
	 */
	public function upload( int $report_id, array $file ) {
		global $wpdb;
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type || ! current_user_can( 'edit_post', $report_id ) || 'draft' !== $post->post_status ) {
			return new WP_Error( 'feuer_einsatz_photo_forbidden', __( 'Fotos können nur zu einem bearbeitbaren Entwurf hochgeladen werden. Öffnen Sie den Entwurf erneut und prüfen Sie Ihre Rechte.', 'feuer-einsatz' ) );
		}
		if ( ! isset( $file['error'], $file['size'], $file['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'feuer_einsatz_photo_upload_invalid', __( 'Die Fotodatei wurde nicht vollständig übertragen. Wählen Sie eine Datei erneut aus und wiederholen Sie den Upload.', 'feuer-einsatz' ) );
		}
		return $this->store( $report_id, $file['tmp_name'], true );
	}

	/**
	 * Adds an image file from the server (legacy import). The source file is copied, never moved.
	 *
	 * @return int|WP_Error Media row ID.
	 */
	public function import_file( int $report_id, string $path ) {
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'feuer_einsatz_photo_import_invalid', __( 'Die Bilddatei oder der Einsatz für den Import wurde nicht gefunden.', 'feuer-einsatz' ) );
		}
		return $this->store( $report_id, $path, false );
	}

	/** @return int|WP_Error */
	private function store( int $report_id, string $source, bool $is_upload ) {
		global $wpdb;
		$media_settings = \FeuerEinsatz\Settings\Settings::all( \FeuerEinsatz\Settings\Settings::MEDIA );
		$max_photos = max( 1, min( 100, (int) ( $media_settings['max_photos'] ?? self::MAX_PHOTOS ) ) );
		$max_px     = max( 400, min( 4000, (int) ( $media_settings['public_max_px'] ?? 1600 ) ) );
		$quality    = max( 40, min( 100, (int) ( $media_settings['jpeg_quality'] ?? 85 ) ) );
		$file = array( 'tmp_name' => $source );
		$size = (int) filesize( $source );
		if ( $size < 1 || $size > self::MAX_BYTES ) {
			return new WP_Error( 'feuer_einsatz_photo_size_invalid', __( 'Das Foto muss größer als 0 Byte und höchstens 8 MiB groß sein. Verkleinern Sie die Datei und laden Sie sie erneut hoch.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['media'];
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE report_id = %d AND media_role = %s AND status = %s", $report_id, 'photo', 'ready' ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_photo_count_failed', __( 'Die vorhandenen Fotos konnten nicht gezählt werden. Prüfen Sie die Plugin-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( (int) $count >= $max_photos ) {
			return new WP_Error( 'feuer_einsatz_photo_limit_reached', sprintf( __( 'Der Einsatz enthält bereits %d Fotos. Das festgelegte Limit ist erreicht; erhöhen Sie es bei Bedarf unter Einstellungen → Medien.', 'feuer-einsatz' ), $max_photos ) );
		}
		$info = @getimagesize( $file['tmp_name'] );
		$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';
		$extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
		if ( ! isset( $extensions[ $mime ] ) || (int) ( $info[0] ?? 0 ) < 1 || (int) ( $info[1] ?? 0 ) < 1 || (int) $info[0] * (int) $info[1] > self::MAX_PIXELS ) {
			return new WP_Error( 'feuer_einsatz_photo_type_invalid', __( 'Erlaubt sind lesbare JPEG-, PNG- oder WebP-Bilder mit höchstens 12 Megapixeln. Wählen Sie ein anderes Foto.', 'feuer-einsatz' ) );
		}
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
			return new WP_Error( 'feuer_einsatz_photo_gd_missing', __( 'Die PHP-GD-Erweiterung für sichere öffentliche Bildkopien fehlt. Aktivieren Sie GD auf dem Server; das Original wurde nicht gespeichert.', 'feuer-einsatz' ) );
		}
		$private_root = Path_Policy::private_root();
		$public_root = Path_Policy::public_root();
		if ( is_wp_error( $private_root ) ) {
			return $private_root;
		}
		if ( is_wp_error( $public_root ) ) {
			return $public_root;
		}
		$uuid = wp_generate_uuid4();
		$private_relative = 'photos/' . $report_id . '/' . $uuid . '.' . $extensions[ $mime ];
		$public_relative = 'public/photos/' . $report_id . '/' . $uuid . '.jpg';
		$private_file = trailingslashit( $private_root ) . $private_relative;
		$public_file = trailingslashit( $public_root ) . $public_relative;
		if ( ! wp_mkdir_p( dirname( $private_file ) ) || ! wp_mkdir_p( dirname( $public_file ) ) ) {
			return new WP_Error( 'feuer_einsatz_photo_directory_failed', __( 'Der Speicherordner für das Foto konnte nicht angelegt werden. Prüfen Sie die Dateisystemrechte des privaten und öffentlichen Bildspeichers.', 'feuer-einsatz' ) );
		}
		if ( ! self::directory_within( dirname( $private_file ), $private_root ) || ! self::directory_within( dirname( $public_file ), $public_root ) ) {
			return new WP_Error( 'feuer_einsatz_photo_directory_unsafe', __( 'Ein Fotoordner liegt außerhalb des vorgesehenen Speicherorts. Prüfen Sie symbolische Links und die Serverkonfiguration; die Datei wurde nicht gespeichert.', 'feuer-einsatz' ) );
		}
		$binary = file_get_contents( $file['tmp_name'] );
		$image = false !== $binary ? @imagecreatefromstring( $binary ) : false;
		unset( $binary );
		if ( false === $image ) {
			return new WP_Error( 'feuer_einsatz_photo_decode_failed', __( 'Das Foto konnte nicht sicher dekodiert werden. Wählen Sie ein anderes JPEG-, PNG- oder WebP-Bild.', 'feuer-einsatz' ) );
		}
		$width = imagesx( $image );
		$height = imagesy( $image );
		$ratio = min( 1, $max_px / max( $width, $height ) );
		$target_width = max( 1, (int) round( $width * $ratio ) );
		$target_height = max( 1, (int) round( $height * $ratio ) );
		$public_image = imagecreatetruecolor( $target_width, $target_height );
		if ( false === $public_image ) {
			imagedestroy( $image );
			return new WP_Error( 'feuer_einsatz_photo_processing_failed', __( 'Für die öffentliche Bildkopie konnte kein Arbeitsspeicher reserviert werden. Verkleinern Sie das Foto und versuchen Sie es erneut.', 'feuer-einsatz' ) );
		}
		$white = imagecolorallocate( $public_image, 255, 255, 255 );
		imagefill( $public_image, 0, 0, $white );
		imagecopyresampled( $public_image, $image, 0, 0, 0, 0, $target_width, $target_height, $width, $height );
		imagedestroy( $image );
		$temp_file = $public_file . '.tmp';
		$saved = imagejpeg( $public_image, $temp_file, $quality );
		imagedestroy( $public_image );
		if ( ! $saved || ! ( $is_upload ? move_uploaded_file( $file['tmp_name'], $private_file ) : copy( $file['tmp_name'], $private_file ) ) ) {
			@unlink( $temp_file );
			return new WP_Error( 'feuer_einsatz_photo_write_failed', __( 'Das Foto konnte nicht im geschützten Originalspeicher und als öffentliche Kopie gespeichert werden. Prüfen Sie die Dateisystemrechte und versuchen Sie es erneut.', 'feuer-einsatz' ) );
		}
		@chmod( $private_file, 0600 );
		if ( ! rename( $temp_file, $public_file ) ) {
			@unlink( $temp_file );
			@unlink( $private_file );
			return new WP_Error( 'feuer_einsatz_photo_publish_failed', __( 'Die öffentliche Bildkopie konnte nicht freigegeben werden. Das hochgeladene Original wurde wieder entfernt. Prüfen Sie die Dateisystemrechte.', 'feuer-einsatz' ) );
		}
		$original_hash = hash_file( 'sha256', $private_file );
		$public_hash = hash_file( 'sha256', $public_file );
		$original_size = filesize( $private_file );
		$public_size = filesize( $public_file );
		if ( false === $original_hash || false === $public_hash || false === $original_size || false === $public_size ) {
			@unlink( $private_file );
			@unlink( $public_file );
			return new WP_Error( 'feuer_einsatz_photo_integrity_unavailable', __( 'Die gespeicherten Fotodateien konnten nicht auf Größe und Prüfsumme kontrolliert werden. Die Dateien wurden wieder entfernt; prüfen Sie den Dateispeicher.', 'feuer-einsatz' ) );
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			@unlink( $private_file );
			@unlink( $public_file );
			return new WP_Error( 'feuer_einsatz_photo_url_unavailable', __( 'Die öffentliche Upload-Adresse konnte nach der Bildverarbeitung nicht ermittelt werden. Die Dateien wurden wieder entfernt; prüfen Sie die WordPress-Upload-Einstellungen.', 'feuer-einsatz' ) );
		}
		$public_url = trailingslashit( $uploads['baseurl'] ) . Path_Policy::PUBLIC_SUBDIRECTORY . '/' . $public_relative;
		$attachment_id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => __( 'Einsatzfoto', 'feuer-einsatz' ), 'post_status' => 'inherit', 'post_parent' => $report_id, 'guid' => $public_url ), $public_file, $report_id, true );
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			@unlink( $private_file );
			@unlink( $public_file );
			return is_wp_error( $attachment_id ) ? $attachment_id : new WP_Error( 'feuer_einsatz_photo_attachment_failed', __( 'Die öffentliche Bildkopie konnte nicht als WordPress-Medium registriert werden. Die Dateien wurden wieder entfernt; prüfen Sie Datenbank und Serverprotokoll.', 'feuer-einsatz' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( (int) $attachment_id, $public_file );
		if ( ! is_array( $metadata ) || ! $metadata ) {
			wp_delete_attachment( (int) $attachment_id, true );
			@unlink( $private_file );
			return new WP_Error( 'feuer_einsatz_photo_thumbnails_failed', __( 'WordPress konnte die Fotominiaturen nicht erzeugen. Das Medium und das Original wurden wieder entfernt; prüfen Sie die Bildverarbeitung des Servers.', 'feuer-einsatz' ) );
		}
		$metadata_saved = wp_update_attachment_metadata( (int) $attachment_id, $metadata );
		if ( ! $metadata_saved && wp_get_attachment_metadata( (int) $attachment_id ) != $metadata ) { // phpcs:ignore -- WordPress already stores the metadata while creating sub-sizes; an unchanged update returns false.
			foreach ( $metadata['sizes'] ?? array() as $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) ) {
					@unlink( dirname( $public_file ) . '/' . basename( (string) $size['file'] ) );
				}
			}
			wp_delete_attachment( (int) $attachment_id, true );
			@unlink( $private_file );
			return new WP_Error( 'feuer_einsatz_photo_metadata_failed', __( 'Die WordPress-Metadaten für die Fotominiaturen konnten nicht gespeichert werden. Medium und Original wurden zur Bereinigung entfernt; prüfen Sie Datenbank und Dateispeicher.', 'feuer-einsatz' ) );
		}
		$inserted = $wpdb->insert( $table, array( 'uuid' => $uuid, 'report_id' => $report_id, 'attachment_id' => (int) $attachment_id, 'media_role' => 'photo', 'original_path' => $private_relative, 'public_path' => $public_relative, 'original_sha256' => $original_hash, 'public_sha256' => $public_hash, 'original_size' => $original_size, 'public_size' => $public_size, 'status' => 'ready', 'created_at' => current_time( 'mysql', true ) ) );
		if ( false === $inserted || (int) $wpdb->insert_id < 1 ) {
			@unlink( $private_file );
			wp_delete_attachment( (int) $attachment_id, true );
			return new WP_Error( 'feuer_einsatz_photo_record_failed', __( 'Das Foto wurde verarbeitet, aber der Plugin-Datenbankeintrag konnte nicht gespeichert werden. WordPress-Medium und privates Original wurden zur Bereinigung markiert; prüfen Sie die Plugin-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Returns only verified public derivative URLs for one report.
	 *
	 * @param int $report_id Report ID.
	 * @return array<int, string>|WP_Error
	 */
	public function public_urls( int $report_id ) {
		$photos = $this->public_photos( $report_id );
		return is_wp_error( $photos ) ? $photos : array_column( $photos, 'url' );
	}

	/** @return array<int, array<string, string>>|WP_Error */
	public function public_photos( int $report_id ) {
		global $wpdb;
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type || ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $report_id ) ) ) {
			return new WP_Error( 'feuer_einsatz_photo_read_forbidden', __( 'Die Fotos dieses Einsatzes sind nicht öffentlich verfügbar.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['media'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT public_path, public_sha256, attachment_id FROM {$table} WHERE report_id = %d AND media_role = %s AND status = %s ORDER BY id ASC LIMIT %d", $report_id, 'photo', 'ready', 100 ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_photo_list_failed', __( 'Die Fotoliste konnte nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( ! $rows ) {
			return array();
		}
		$root = Path_Policy::public_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return new WP_Error( 'feuer_einsatz_photo_url_unavailable', __( 'Die öffentliche Upload-Adresse konnte nicht bestimmt werden. Prüfen Sie die WordPress-Upload-Einstellungen.', 'feuer-einsatz' ) );
		}
		$urls = array();
		foreach ( $rows as $row ) {
			$relative = (string) ( $row['public_path'] ?? '' );
			if ( ! preg_match( '#^public/photos/' . $report_id . '/[a-f0-9-]{36}\.jpg$#D', $relative ) ) {
				return new WP_Error( 'feuer_einsatz_photo_path_invalid', __( 'Ein gespeicherter öffentlicher Fotopfad ist ungültig. Prüfen Sie die Fotodaten in der Plugin-Datenbank.', 'feuer-einsatz' ) );
			}
			$file = Path_Policy::resolve_existing( $root, $relative );
			if ( is_wp_error( $file ) || ! hash_equals( (string) ( $row['public_sha256'] ?? '' ), hash_file( 'sha256', $file ) ?: '' ) ) {
				return new WP_Error( 'feuer_einsatz_photo_integrity_failed', __( 'Eine öffentliche Bildkopie fehlt oder stimmt nicht mit ihrem gespeicherten Prüfwert überein. Prüfen Sie den Dateispeicher; die Fotoliste wird nicht unvollständig ausgegeben.', 'feuer-einsatz' ) );
			}
			$attachment_id = (int) ( $row['attachment_id'] ?? 0 );
			$attachment = $attachment_id > 0 ? get_post( $attachment_id ) : null;
			$valid_attachment = $attachment instanceof \WP_Post && 'attachment' === $attachment->post_type && (int) $attachment->post_parent === $report_id;
			$alt = $valid_attachment ? get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) : '';
			$urls[] = array( 'url' => trailingslashit( $uploads['baseurl'] ) . Path_Policy::PUBLIC_SUBDIRECTORY . '/' . $relative, 'alt' => is_string( $alt ) ? $alt : '', 'caption' => $valid_attachment ? (string) $attachment->post_excerpt : '' );
		}
		return $urls;
	}

	/**
	 * Rejects directories redirected outside the approved root by symlinks.
	 *
	 * @param string $directory Candidate directory.
	 * @param string $root Approved root.
	 * @return bool
	 */
	private static function directory_within( string $directory, string $root ): bool {
		$resolved_directory = realpath( $directory );
		$resolved_root = realpath( $root );
		if ( false === $resolved_directory || false === $resolved_root ) {
			return false;
		}
		$resolved_directory = wp_normalize_path( $resolved_directory );
		$resolved_root = rtrim( wp_normalize_path( $resolved_root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$resolved_directory = strtolower( $resolved_directory );
			$resolved_root = strtolower( $resolved_root );
		}
		return str_starts_with( $resolved_directory, $resolved_root . '/' );
	}
}
