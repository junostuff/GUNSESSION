<?php
declare(strict_types=1);

// Erzeugt ein Ed25519-Schlüsselpaar für Update-Pakete.
// Der geheime Schlüssel bleibt lokal auf deinem Rechner (außerhalb des Repos, Rechte 0600).
// Der öffentliche Schlüssel kommt auf den Server nach shared/keys/update.pub.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$out = $argv[1] ?? '';
if ($out === '') {
    fwrite(STDERR, "Aufruf: php tools/keygen.php <pfad/zur/geheimen-schluesseldatei>\n");
    exit(1);
}
if (file_exists($out)) {
    fwrite(STDERR, "Datei existiert bereits und wird nicht überschrieben.\n");
    exit(1);
}
$dir = realpath(dirname($out));
$repo = realpath(dirname(__DIR__));
if ($dir === false || ($repo !== false && str_starts_with($dir . '/', $repo . '/'))) {
    fwrite(STDERR, "Der geheime Schlüssel darf nicht im Repository liegen.\n");
    exit(1);
}
$kp = sodium_crypto_sign_keypair();
file_put_contents($out, base64_encode(sodium_crypto_sign_secretkey($kp)) . PHP_EOL);
chmod($out, 0600);
echo 'Geheimer Schlüssel gespeichert: ' . $out . PHP_EOL;
echo 'Oeffentlicher Schlüssel (Inhalt von shared/keys/update.pub):' . PHP_EOL;
echo base64_encode(sodium_crypto_sign_publickey($kp)) . PHP_EOL;
