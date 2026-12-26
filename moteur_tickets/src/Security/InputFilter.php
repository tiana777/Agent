<?php
/**
 * POS - Filtre central des paramètres d'URL ($_GET).
 *
 * Les pages legacy recopient leurs paramètres tels quels dans le HTML, le JavaScript
 * ('<?php echo $caisse ?>') et le SQL : plus de 1 100 endroits. Plutôt que de corriger chacun,
 * chaque paramètre connu est ramené à son format attendu (chiffres, identifiant, date, nom)
 * avant que la page ne le lise. Un caractère hors format est retiré, la valeur n'est pas refusée :
 * les écrans gardent leur comportement pour toute valeur légitime.
 *
 * Appelé par PageGuard::requireLogin() (toutes les pages protégées) et par login.php.
 */
namespace Pos\Security;

class InputFilter
{
    /** Numéros : caisse, pièce, table, étage, bip, états, identifiants. */
    private static $chiffres = [
        'caisse', 'point_de_vente', 'pv', 'num_piece', 'piece', 'num_table', 'new_num_table', 'etage', 'bipper',
        'etat_vente', 'par_caisse', 'id_farany', 'profil', 'num_ticket', 'num_ticket_', 'imprim_actif', 'imprim',
        'direction_paiement', 'lecture_login', 'raz', 'terminer', 'autre_caisse', 'bill_id',
    ];
    /** Codes : type de vente, famille, catégorie (lettres, chiffres, _ et -). */
    private static $identifiants = ['type_vente', 'table', 'FA_CodeFamille', 'family', 'category', 'status'];
    /** Dates saisies au calendrier (jj/mm/aaaa ou aaaa-mm-jj). */
    private static $dates = ['date1', 'date2'];
    /** Noms de caissier : texte libre, sans caractères qui sortent d'une chaîne HTML / JS / SQL. */
    private static $noms = ['nom', 'nom_caisse', 'noms', 'vendeur'];

    private static $applique = false;

    public static function apply()
    {
        if (self::$applique) {
            return;
        }
        self::$applique = true;
        foreach ($_GET as $cle => $valeur) {
            if (!is_string($valeur)) {
                // Tableau passé par l'URL (?caisse[]=...) : aucun écran n'en attend.
                if (self::connu($cle)) {
                    $_GET[$cle] = '';
                }
                continue;
            }
            $propre = self::nettoyer($cle, $valeur);
            if ($propre !== $valeur) {
                $_GET[$cle] = $propre;
                if (isset($_REQUEST[$cle]) && $_REQUEST[$cle] === $valeur) {
                    $_REQUEST[$cle] = $propre;
                }
            }
        }
        self::appliquerPost();
    }

    /**
     * Mêmes règles pour $_POST, limitées aux numéros, au type de vente et aux dates. Les champs de texte des
     * écrans d'administration (noms, familles, chemins d'imprimante) ne sont pas touchés : ils sont déjà
     * paramétrés côté SQL et un nettoyage casserait des valeurs légitimes (ex. \\serveur\imprimante).
     */
    private static function appliquerPost()
    {
        foreach ($_POST as $cle => $valeur) {
            if (!self::cleDePost($cle)) {
                continue;
            }
            // Un numéro de pièce de la borne est alphanumérique (varchar 13) : en POST on garde lettres, chiffres, _ et -.
            $propre = is_string($valeur)
                ? ($cle === 'num_piece' ? preg_replace('/[^A-Za-z0-9_\-]/', '', $valeur) : self::nettoyer($cle, $valeur))
                : '';
            if ($propre !== $valeur) {
                $_POST[$cle] = $propre;
                if (isset($_REQUEST[$cle]) && $_REQUEST[$cle] === $valeur) {
                    $_REQUEST[$cle] = $propre;
                }
            }
        }
    }

    private static function cleDePost($cle)
    {
        // id_farany : save_billetage.php le valide lui-même et répond 400 ; le réduire à ses chiffres ferait accepter une valeur piégée.
        if ($cle === 'id_farany') {
            return false;
        }
        return in_array($cle, self::$chiffres, true) || in_array($cle, self::$dates, true) || $cle === 'type_vente';
    }

    public static function nettoyer($cle, $valeur)
    {
        if (in_array($cle, self::$chiffres, true)) {
            return preg_replace('/[^0-9]/', '', $valeur);
        }
        if (in_array($cle, self::$identifiants, true)) {
            return preg_replace('/[^A-Za-z0-9_\-]/', '', $valeur);
        }
        if (in_array($cle, self::$dates, true)) {
            return preg_replace('/[^0-9\/\-]/', '', $valeur);
        }
        if (in_array($cle, self::$noms, true)) {
            return preg_replace('/[<>"\'`\\\\\x00-\x1F]/', '', $valeur);
        }
        return $valeur;
    }

    private static function connu($cle)
    {
        return in_array($cle, self::$chiffres, true) || in_array($cle, self::$identifiants, true)
            || in_array($cle, self::$dates, true) || in_array($cle, self::$noms, true);
    }
}
