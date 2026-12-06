<?php
/**
 * Builds the upload ZIP:  php build-zip.php [output.zip]
 * Entries use forward slashes (WordPress's unzip refuses backslashes) and
 * leave out tests/ and dot-files. Needs the zip extension.
 */

$root = realpath( __DIR__ . '/..' );
$out  = $argv[1] ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wanaan-rent-cars.zip';
if ( is_file( $out ) ) {
	unlink( $out );
}
$zip = new ZipArchive();
if ( true !== $zip->open( $out, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Cannot write {$out}\n" );
	exit( 1 );
}
$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
$n     = 0;
foreach ( $files as $file ) {
	$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
	if ( 0 === strpos( $relative, 'tests/' ) || 0 === strpos( basename( $relative ), '.' ) || '.zip' === substr( $relative, -4 ) ) {
		continue;
	}
	$zip->addFile( $file->getPathname(), 'wanaan-rent-cars/' . $relative );
	$n++;
}
$zip->close();
echo "Wrote {$out} ({$n} files)\n";
