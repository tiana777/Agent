<?php
namespace Pos\Core;

/**
 * Réécrit src/Core/Signature.php avec un nouvel e-mail, appelé uniquement depuis admin_signature.php
 * (super_admin + mot de passe du coffre). Écriture atomique (fichier temporaire puis renommage) et relecture
 * de contrôle avant de considérer le changement réussi.
 */
final class SignatureCoffre
{
    /** Suite de 0 et de 1, 8 bits par octet. */
    private static function versBinaire($texte)
    {
        $bits = '';
        foreach (str_split((string)$texte) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        return $bits;
    }

    /** @return true|string true si réussi, sinon un message d'erreur */
    public static function regenerer($email)
    {
        $email = trim((string)$email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'adresse invalide';
        }
        $fichier = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Core' . DIRECTORY_SEPARATOR . 'Signature.php';
        if (!is_writable(dirname($fichier))) {
            return 'dossier non modifiable (vérifiez les droits NTFS)';
        }
        $empreinte = hash('sha256', $email);
        // Le texte n'est jamais écrit en clair dans le fichier : suite de bits (8 par caractère), plus deux copies codées autrement.
        $binaire = self::versBinaire($email);
        $copieB64 = base64_encode(strrev($binaire));
        $copieHex = bin2hex(strrev($email));

        $php = "<?php\n"
            . "namespace Pos\\Core;\n\n"
            . "/**\n"
            . " * Signature du développeur imprimée en bas de la facture (« Developed by »), stockée en binaire.\n"
            . " * Modifiable uniquement via www/pos/pages/admin_signature.php (super_admin + mot de passe dédié).\n"
            . " * Générée automatiquement le " . date('Y-m-d H:i:s') . " : ne pas éditer à la main.\n"
            . " */\n"
            . "final class Signature\n"
            . "{\n"
            . "    private const EMPREINTE = '" . $empreinte . "';\n"
            . "    private const BITS = '" . $binaire . "';\n"
            . "    private const COPIE_B64 = '" . $copieB64 . "';\n"
            . "    private const COPIE_HEX = '" . $copieHex . "';\n\n"
            . "    /** E-mail du développeur : décodé depuis les bits, vérifié par son empreinte SHA-256 (copies de secours si altéré). */\n"
            . "    public static function email()\n"
            . "    {\n"
            . "        \$bits = [self::BITS, strrev((string)base64_decode(self::COPIE_B64))];\n"
            . "        foreach (\$bits as \$b) {\n"
            . "            \$candidat = '';\n"
            . "            if (strlen(\$b) > 0 && strlen(\$b) % 8 === 0 && preg_match('/^[01]+\$/', \$b)) {\n"
            . "                foreach (str_split(\$b, 8) as \$octet) {\n"
            . "                    \$candidat .= chr(bindec(\$octet));\n"
            . "                }\n"
            . "            }\n"
            . "            if (hash_equals(self::EMPREINTE, hash('sha256', \$candidat))) {\n"
            . "                return \$candidat;\n"
            . "            }\n"
            . "        }\n"
            . "        \$hex = strrev((string)@hex2bin(self::COPIE_HEX));\n"
            . "        return hash_equals(self::EMPREINTE, hash('sha256', \$hex)) ? \$hex : '';\n"
            . "    }\n\n"
            . "    public static function ligne()\n"
            . "    {\n"
            . "        \$e = self::email();\n"
            . "        return \$e === '' ? '' : 'Developed by : ' . \$e;\n"
            . "    }\n"
            . "}\n";

        $tmp = $fichier . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $php) === false) {
            return 'écriture impossible (droits insuffisants ?)';
        }
        // Vérifie que le fichier temporaire est syntaxiquement correct et renvoie bien le bon e-mail avant de l'activer.
        $controle = @shell_exec('"' . PHP_BINARY . '" -l "' . $tmp . '" 2>&1');
        if ($controle === null || strpos($controle, 'No syntax errors') === false) {
            @unlink($tmp);
            return 'le fichier généré ne passe pas le contrôle de syntaxe';
        }
        if (!@rename($tmp, $fichier)) {
            @unlink($tmp);
            return 'renommage du fichier impossible';
        }
        // OPcache garde l'ancienne version compilée en mémoire : on force le rechargement du fichier modifié.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($fichier, true);
        }
        clearstatcache(true, $fichier);
        if (!class_exists('Pos\\Core\\SignatureVerif__jamais', false)) {
            // Relecture de contrôle en isolant l'exécution (processus séparé) pour éviter tout conflit avec
            // la classe Signature déjà chargée dans ce processus.
            $verif = @shell_exec(
                '"' . PHP_BINARY . '" -r '
                . escapeshellarg('require ' . var_export($fichier, true) . '; echo \\Pos\\Core\\Signature::email();')
            );
            if (trim((string)$verif) !== $email) {
                return 'relecture de contrôle différente de la valeur attendue';
            }
        }
        return true;
    }
}
