<?php
namespace Pos\Core;

/**
 * Signature du développeur imprimée en bas de la facture (« Developed by »), stockée en binaire.
 * Modifiable uniquement via www/pos/pages/admin_signature.php (super_admin + mot de passe dédié).
 * Générée automatiquement le 2026-12-21 20:42:04 : ne pas éditer à la main.
 */
final class Signature
{
    private const EMPREINTE = '1f19aa2a40e626d39e11c7ced92079d9620e10566dde917f92ea8c62e556c371';
    private const BITS = '01110100011010010110000101101110011000010010111001100010011001010110111001101010011000010110110101101001011011100010111001110010011000010110101101101111011101000110111101101101011000010110110001100001011011000110000101000000011001110110110101100001011010010110110000101110011000110110111101101101';
    private const COPIE_B64 = 'MTAxMTAxMTAxMTExMDExMDExMDAwMTEwMDExMTAxMDAwMDExMDExMDEwMDEwMTEwMTAwMDAxMTAxMDExMDExMDExMTAwMTEwMDAwMDAwMTAxMDAwMDExMDAwMTEwMTEwMTAwMDAxMTAwMDExMDExMDEwMDAwMTEwMTAxMTAxMTAxMTExMDExMDAwMTAxMTEwMTExMTAxMTAxMTAxMDExMDEwMDAwMTEwMDEwMDExMTAwMTExMDEwMDAxMTEwMTEwMTAwMTAxMTAxMDExMDExMDEwMDAwMTEwMDEwMTAxMTAwMTExMDExMDEwMTAwMTEwMDEwMDAxMTAwMTExMDEwMDEwMDAwMTEwMDExMTAxMTAxMDAwMDExMDEwMDEwMTEwMDAxMDExMTA=';
    private const COPIE_HEX = '6d6f632e6c69616d6740616c616c616d6f746f6b61722e6e696d616a6e65622e616e616974';

    /** E-mail du développeur : décodé depuis les bits, vérifié par son empreinte SHA-256 (copies de secours si altéré). */
    public static function email()
    {
        $bits = [self::BITS, strrev((string)base64_decode(self::COPIE_B64))];
        foreach ($bits as $b) {
            $candidat = '';
            if (strlen($b) > 0 && strlen($b) % 8 === 0 && preg_match('/^[01]+$/', $b)) {
                foreach (str_split($b, 8) as $octet) {
                    $candidat .= chr(bindec($octet));
                }
            }
            if (hash_equals(self::EMPREINTE, hash('sha256', $candidat))) {
                return $candidat;
            }
        }
        $hex = strrev((string)@hex2bin(self::COPIE_HEX));
        return hash_equals(self::EMPREINTE, hash('sha256', $hex)) ? $hex : '';
    }

    public static function ligne()
    {
        $e = self::email();
        return $e === '' ? '' : 'Developed by : ' . $e;
    }
}
