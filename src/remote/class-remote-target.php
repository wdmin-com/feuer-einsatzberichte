<?php
/**
 * A place outside the website that receives copies (FTP/FTPS server, OneDrive).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Remote_Target {
	public function id(): string;

	public function label(): string;

	/** Enabled in the settings and with stored credentials. */
	public function ready(): bool;

	/**
	 * Uploads a local file to a path relative to the target folder; replaces an existing file.
	 * Implementations upload to a temporary name first or use a resumable session.
	 *
	 * @return array{size: int}|\WP_Error
	 */
	public function put( string $local, string $relative );

	/** @return array<int, string>|\WP_Error File names in a folder relative to the target folder. */
	public function list( string $relative_dir );

	/** @return true|\WP_Error */
	public function delete( string $relative );

	/** @return true|\WP_Error Connects, writes and deletes a small test file. */
	public function test();
}
