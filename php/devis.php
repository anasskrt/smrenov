<?php
/**
 * Réception du formulaire de devis et envoi par email (SMTP).
 * Appelé par le site sur POST /api/devis (voir nginx.conf). Ce fichier n'est pas dans le dossier public.
 *
 * Configuration par variables d'environnement (onglet « Environment » de Dokploy) :
 *   MAIL_TO      adresse qui reçoit les demandes (obligatoire)
 *   SMTP_HOST    serveur SMTP, ex. smtp.gmail.com (obligatoire)
 *   SMTP_PORT    587 par défaut
 *   SMTP_SECURE  tls (STARTTLS, port 587, par défaut), ssl (port 465) ou none
 *   SMTP_USER    identifiant SMTP (vide = pas d'authentification)
 *   SMTP_PASS    mot de passe SMTP (pour Gmail : un « mot de passe d'application »)
 *   MAIL_FROM    expéditeur, = SMTP_USER par défaut (s'il s'agit d'une adresse email), sinon MAIL_TO
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

require '/var/www/vendor/autoload.php';

const RATE_LIMIT = 5;          // demandes maximum…
const RATE_WINDOW = 600;       // …par adresse IP sur 10 minutes
const SITE_NAME = 'smrenov24';

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

/** Réponse JSON pour le script du site, redirection vers le formulaire pour un envoi sans JavaScript. */
function reply(int $status, string $message, bool $wantsJson): never
{
	if ($wantsJson) {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode(['ok' => $status < 400, 'message' => $message], JSON_UNESCAPED_UNICODE);
	} else {
		header('Location: /?devis=' . ($status < 400 ? 'envoye' : 'erreur') . '#devis', true, 303);
	}
	exit;
}

function env(string $name, string $default = ''): string
{
	$value = getenv($name);
	return $value === false || $value === '' ? $default : trim($value);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	header('Allow: POST');
	reply(405, 'Méthode non autorisée.', true);
}

// Refuse les envois depuis un autre site (le navigateur envoie toujours l'en-tête Origin sur un POST).
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== strtok($_SERVER['HTTP_HOST'] ?? '', ':')) {
	reply(403, 'Origine non autorisée.', $wantsJson);
}

// Champ piège : rempli uniquement par les robots. On répond « envoyé » sans rien envoyer.
if (trim((string) ($_POST['_gotcha'] ?? '')) !== '') {
	reply(200, 'Demande envoyée.', $wantsJson);
}

// Validation
$phone = trim((string) ($_POST['telephone'] ?? ''));
$email = trim((string) ($_POST['email'] ?? ''));
$consent = isset($_POST['consentement']);

if (!preg_match('/^\+?[0-9 .\-()]{10,20}$/', $phone)) {
	reply(422, 'Numéro de téléphone invalide.', $wantsJson);
}
if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
	reply(422, 'Adresse email invalide.', $wantsJson);
}
if (!$consent) {
	reply(422, 'Merci de cocher la case de consentement.', $wantsJson);
}

// Limite anti-abus par IP. Derrière Traefik, la vraie IP est la DERNIÈRE de X-Forwarded-For
// (les précédentes peuvent être inventées par le client).
// Seule une empreinte de l'IP est conservée, quelques minutes, dans le dossier temporaire du conteneur.
$forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
$ip = trim((string) end($forwarded));
$bucket = sys_get_temp_dir() . '/devis-' . hash('sha256', $ip . '|' . SITE_NAME);
$now = time();
$hits = array_filter(
	array_map('intval', explode(',', (string) @file_get_contents($bucket))),
	fn(int $t) => $t > $now - RATE_WINDOW,
);
if (count($hits) >= RATE_LIMIT) {
	reply(429, 'Trop de demandes. Réessayez dans quelques minutes ou appelez-nous.', $wantsJson);
}
$hits[] = $now;
@file_put_contents($bucket, implode(',', $hits), LOCK_EX);

// Configuration SMTP
$to = env('MAIL_TO');
$host = env('SMTP_HOST');
if ($to === '' || $host === '') {
	error_log('[devis] MAIL_TO ou SMTP_HOST manquant : configurez les variables d’environnement.');
	reply(500, 'Envoi indisponible pour le moment.', $wantsJson);
}
$user = env('SMTP_USER');
$secure = strtolower(env('SMTP_SECURE', 'tls'));

$mail = new PHPMailer(true);
try {
	$mail->isSMTP();
	$mail->Host = $host;
	$mail->Port = (int) env('SMTP_PORT', $secure === 'ssl' ? '465' : '587');
	$mail->SMTPSecure = match ($secure) {
		'ssl' => PHPMailer::ENCRYPTION_SMTPS,
		'none' => '',
		default => PHPMailer::ENCRYPTION_STARTTLS,
	};
	$mail->SMTPAutoTLS = $secure !== 'none';
	if ($user !== '') {
		$mail->SMTPAuth = true;
		$mail->Username = $user;
		$mail->Password = env('SMTP_PASS');
	}
	$mail->Timeout = 15;
	$mail->CharSet = PHPMailer::CHARSET_UTF8;

	// Expéditeur : MAIL_FROM, sinon l'identifiant SMTP s'il s'agit d'une adresse email, sinon MAIL_TO
	$from = env('MAIL_FROM', filter_var($user, FILTER_VALIDATE_EMAIL) !== false ? $user : $to);
	$mail->setFrom($from, 'Site ' . SITE_NAME);
	$mail->addAddress($to);
	$mail->addReplyTo($email); // « Répondre » écrit directement au client

	$page = (string) ($_SERVER['HTTP_REFERER'] ?? '');
	$date = (new DateTime('now', new DateTimeZone('Europe/Paris')))->format('d/m/Y à H:i');

	$mail->Subject = 'Nouvelle demande de devis : ' . $phone;
	$mail->Body = "Nouvelle demande de devis reçue depuis le site " . SITE_NAME . ".\n\n"
		. "Téléphone : {$phone}\n"
		. "Email : {$email}\n"
		. "Date : le {$date}\n"
		. ($page !== '' ? "Envoyé depuis : {$page}\n" : '')
		. "\nRépondez directement à ce message pour écrire au client.\n";

	$mail->send();
} catch (MailException $e) {
	error_log('[devis] Échec de l’envoi : ' . $mail->ErrorInfo);
	reply(502, 'L’envoi a échoué.', $wantsJson);
}

reply(200, 'Demande envoyée.', $wantsJson);
