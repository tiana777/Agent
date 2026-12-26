<?php
/**
 * POS - Service d'Impression Thermique Directe ESC/POS (80mm)
 * Impression directe sans boîte de dialogue vers l'imprimante thermique (CashPrinter)
 */
namespace Pos\Services;
class ThermalPrinter
{
    private $printerName;
    private $psScriptPath;
    private $wwwRoot;
    public function __construct($printerName = null)
    {
        $config = \Pos\Core\Config::getInstance();
        $this->printerName = $printerName ?: $config->getPrinter('cash');
        $this->wwwRoot = rtrim($config->getWwwRoot(), '/\\');
        $this->psScriptPath = $this->wwwRoot . '/pos/printing/print_raw.ps1';
    }
    /**
     * Dossier de la file d'impression lue par cashprinter_watcher.ps1.
     * POS_PRINT_QUEUE permet aux tests d'utiliser une file à part (aucun ticket ne part sur les imprimantes).
     */
    public static function queueDir()
    {
        $env = getenv('POS_PRINT_QUEUE');
        if ($env !== false && $env !== '') {
            return rtrim($env, '/\\');
        }
        return rtrim(\Pos\Core\Config::getInstance()->getWwwRoot(), '/\\')
            . DIRECTORY_SEPARATOR . 'pos' . DIRECTORY_SEPARATOR . 'printing' . DIRECTORY_SEPARATOR . 'raw_queue';
    }

    /**
     * Dépose un ticket dans la file d'impression (< 2 ms, aucun blocage de la caisse).
     * Ordre d'écriture imposé par le watcher, qui ne lit que les fichiers *.bin :
     *   1. ticket_X.bin.printer (imprimante visée) ;
     *   2. ticket_X.bin.tmp (contenu) puis renommage en ticket_X.bin.
     * Ainsi le watcher ne voit jamais un ticket incomplet ni un ticket sans son imprimante
     * (avant : le .bin était écrit en premier et pouvait partir sur l'imprimante par défaut).
     */
    public function printRaw($rawBytes)
    {
        $queueDir = self::queueDir();
        if (!is_dir($queueDir) && !@mkdir($queueDir, 0777, true)) {
            error_log('[POS PRINT] File d impression introuvable : ' . $queueDir);
            return false;
        }
        $jobFile = $queueDir . DIRECTORY_SEPARATOR . 'ticket_' . date('YmdHis') . '_' . str_replace('.', '', uniqid('', true)) . '.bin';
        if (@file_put_contents($jobFile . '.printer', (string)$this->printerName) === false
            || @file_put_contents($jobFile . '.tmp', $rawBytes) === false
            || !@rename($jobFile . '.tmp', $jobFile)) {
            @unlink($jobFile . '.tmp');
            @unlink($jobFile . '.printer');
            error_log('[POS PRINT] Impossible d ecrire le ticket dans ' . $queueDir);
            return false;
        }
        return true;
    }

    /**
     * Convertit UTF-8 vers Windows-1252 pour imprimante thermique ESC/POS (48 colonnes)
     */
    private function toCp1252($str)
    {
        $str = (string)$str;
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($str, 'Windows-1252', 'UTF-8');
        }
        if (function_exists('utf8_decode')) {
            return pos_utf8_decode($str);
        }
        return $str;
    }
    /**
     * Charge une image (JPG ou PNG) via un chemin relatif
     */
    private function loadImageFromRelative($relativePath)
    {
        $fullPath = $this->wwwRoot . '/' . ltrim(str_replace('\\', '/', $relativePath), '/');
        if (!file_exists($fullPath)) {
            error_log('[POS PRINT] Logo introuvable : ' . $fullPath);
            return false;
        }
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        if (($ext === 'jpg' || $ext === 'jpeg') && function_exists('imagecreatefromjpeg')) {
            return @imagecreatefromjpeg($fullPath);
        }
        if ($ext === 'png' && function_exists('imagecreatefrompng')) {
            return @imagecreatefrompng($fullPath);
        }
        return false;
    }
    /**
     * Convertit une ressource image GD en commande raster monochrome ESC/POS (GS v 0)
     */
    private function imageToRasterEscPos($src, $maxWidth = 384, $threshold = 165)
    {
        if (!$src) {
            return '';
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            return '';
        }
        $newW = ($w > $maxWidth) ? $maxWidth : $w;
        $newH = (int)round($h * ($newW / $w));
        $img = imagecreatetruecolor($newW, $newH);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $white);
        imagecopyresampled($img, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
        $bytesPerRow = (int)ceil($newW / 8);
        $data = '';
        for ($y = 0; $y < $newH; $y++) {
            for ($xb = 0; $xb < $bytesPerRow; $xb++) {
                $byte = 0;
                for ($bit = 0; $bit < 8; $bit++) {
                    $x = ($xb * 8) + $bit;
                    if ($x < $newW) {
                        $rgb = imagecolorat($img, $x, $y);
                        $r = ($rgb >> 16) & 0xFF;
                        $g = ($rgb >> 8) & 0xFF;
                        $b = $rgb & 0xFF;
                        $lum = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                        if ($lum < $threshold) {
                            $byte |= (1 << (7 - $bit));
                        }
                    }
                }
                $data .= chr($byte);
            }
        }
        imagedestroy($img);
        $GS = "\x1d";
        $xL = $bytesPerRow & 0xFF;
        $xH = ($bytesPerRow >> 8) & 0xFF;
        $yL = $newH & 0xFF;
        $yH = ($newH >> 8) & 0xFF;
        return $GS . "v0\x00" . chr($xL) . chr($xH) . chr($yL) . chr($yH) . $data . "\n";
    }
    /**
     * Trouve une police .ttf disponible sur le serveur (Windows / Linux)
     */
    private function findTrueTypeFont($bold = false)
    {
        $candidates = $bold
            ? [
                'C:/Windows/Fonts/arialbd.ttf',
                'C:/Windows/Fonts/calibrib.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            ]
            : [
                'C:/Windows/Fonts/arial.ttf',
                'C:/Windows/Fonts/calibri.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            ];
        foreach ($candidates as $font) {
            if (is_file($font)) {
                return $font;
            }
        }
        return null;
    }
    /**
     * Dessine un texte agrandi aligné à gauche avec repli propre si imagettftext est absent
     */
    private function drawLeftAlignedText($canvas, $text, $fontSizePt, $leftX, $topY, $black, $bold = false)
    {
        $fontPath = $this->findTrueTypeFont($bold);
        if (function_exists('imagettftext') && $fontPath !== null) {
            $bbox = imagettftext($canvas, $fontSizePt, 0, 0, 0, $black, $fontPath, $text);
            $textH = abs($bbox[7] - $bbox[1]);
            $x = $leftX;
            $y = $topY + $textH;
            imagettftext($canvas, $fontSizePt, 0, $x, $y, $black, $fontPath, $text);
            if ($bold) {
                imagettftext($canvas, $fontSizePt, 0, $x + 1, $y, $black, $fontPath, $text);
            }
            return $topY + $textH + 6;
        }
        $gdFont = $bold ? 5 : 3;
        $scale = $bold ? 3 : 2;
        $w = imagefontwidth($gdFont) * strlen($text);
        $h = imagefontheight($gdFont);
        $tmp = imagecreatetruecolor($w, $h);
        $bg = imagecolorallocate($tmp, 255, 255, 255);
        $fg = imagecolorallocate($tmp, 0, 0, 0);
        imagefill($tmp, 0, 0, $bg);
        imagestring($tmp, $gdFont, 0, 0, $text, $fg);
        $dstW = $w * $scale;
        $dstH = $h * $scale;
        imagecopyresized($canvas, $tmp, $leftX, $topY, 0, 0, $dstW, $dstH, $w, $h);
        imagedestroy($tmp);
        return $topY + $dstH + 4;
    }
    /**
     * Génère un bandeau 384px : logo à gauche (marge min, agrandi) + "Ticket N°" et numéro à droite (alignés droit, agrandis)
     */
    private function buildLogoAndTicketRow($relativeLogoPath, $ticketNum, $maxWidth = 384)
    {
        if (!function_exists('imagecreatetruecolor')) {
            return '';
        }
        $rowH = 148;
        $canvas = imagecreatetruecolor($maxWidth, $rowH);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $black = imagecolorallocate($canvas, 0, 0, 0);
        imagefill($canvas, 0, 0, $white);
        $leftMargin = 3;
        $rightMargin = 3;
        $src = $this->loadImageFromRelative($relativeLogoPath);
        if ($src) {
            $w = imagesx($src);
            $h = imagesy($src);
            $logoMaxW = 210;
            $logoMaxH = $rowH - 6;
            $scale = min($logoMaxW / max(1, $w), $logoMaxH / max(1, $h));
            $logoW = max(1, (int)round($w * $scale));
            $logoH = max(1, (int)round($h * $scale));
            $yOffset = (int)(($rowH - $logoH) / 2);
            imagecopyresampled($canvas, $src, $leftMargin, $yOffset, 0, 0, $logoW, $logoH, $w, $h);
            imagedestroy($src);
        }
        $label = "Ticket N°";
        $numStr = (string)$ticketNum;
        if ($numStr === '') {
            $numStr = '0';
        }
        $fontPath = $this->findTrueTypeFont(false);
        $fontPathBold = $this->findTrueTypeFont(true);
        $useTtf = ($fontPath !== null && $fontPathBold !== null && function_exists('imagettftext') && function_exists('imagettfbbox'));
        if ($useTtf) {
            $bboxL = @imagettfbbox(16, 0, $fontPath, $label);
            if ($bboxL === false) {
                $useTtf = false;
            } else {
                $labelW = abs($bboxL[2] - $bboxL[0]);
                $labelH = abs($bboxL[7] - $bboxL[1]);
                $bboxN = @imagettfbbox(34, 0, $fontPathBold, $numStr);
                if ($bboxN === false) {
                    $useTtf = false;
                } else {
                    $numW = abs($bboxN[2] - $bboxN[0]);
                    $numH = abs($bboxN[7] - $bboxN[1]);
                    $blockW = max($labelW, $numW);
                    $blockH = $labelH + $numH + 10;
                    $textX = max(0, $maxWidth - $rightMargin - (int)$blockW);
                    $textY = (int)(($rowH - $blockH) / 2) + (int)$labelH;
                    @imagettftext($canvas, 16, 0, $textX, $textY, $black, $fontPath, $label);
                    $numY = $textY + (int)$numH + 6;
                    @imagettftext($canvas, 34, 0, $textX, $numY, $black, $fontPathBold, $numStr);
                }
            }
        }
        if (!$useTtf) {
            $labelW = imagefontwidth(5) * strlen($label);
            $numW = imagefontwidth(5) * strlen($numStr);
            $blockW = max($labelW, $numW);
            $textX = max(0, $maxWidth - $rightMargin - $blockW);
            $textY = (int)(($rowH - 20) / 2);
            imagestring($canvas, 5, $textX, $textY, $label, $black);
            imagestring($canvas, 5, $textX, $textY + 12, $numStr, $black);
        }
        $raster = $this->imageToRasterEscPos($canvas, $maxWidth, 165);
        imagedestroy($canvas);
        return $raster;
    }
    /**
     * Génère un ticket de caisse 80mm ESC/POS (48 colonnes) - mode production
     */
    public function buildReceipt($orderHeader, $orderLines)
    {
        // Suppléments : chacun juste sous son plat (sans effet si les lignes n'ont pas d'id_ligne_parent).
        $orderLines = SupplementService::regrouper(is_array($orderLines) ? $orderLines : iterator_to_array($orderLines, false));
        // Modèle dessiné dans l'éditeur de tickets (admin) : il remplace ce ticket s'il est affecté.
        $donnees = TicketModeles::donneesCommande($orderHeader, $orderLines, 'FACTURE', true);
        $modele = TicketModeles::rendre('facture', $donnees);
        if ($modele === null) {
            $modele = TicketsPro::vente($donnees);   // mise en page par défaut ; le ticket texte ci-dessous sert de secours
        }
        if ($modele !== null) {
            return $modele;
        }
        $ESC = "\x1b";
        $GS  = "\x1d";
        $pv          = isset($orderHeader['point_de_vente']) ? trim((string)$orderHeader['point_de_vente']) : '';
        $caisse      = isset($orderHeader['caisse']) ? trim((string)$orderHeader['caisse']) : '1';
        $ticket      = isset($orderHeader['num_ticket']) && $orderHeader['num_ticket'] !== ''
            ? (string)$orderHeader['num_ticket']
            : (isset($orderHeader['num_piece']) ? (string)$orderHeader['num_piece'] : '');
        $caissier    = isset($orderHeader['caissier']) ? trim((string)$orderHeader['caissier']) : '';
        $vendeur     = isset($orderHeader['vendeur']) ? trim((string)$orderHeader['vendeur']) : (isset($orderHeader['serveur']) ? trim((string)$orderHeader['serveur']) : '');
        $paiement    = isset($orderHeader['type_paiement']) ? trim((string)$orderHeader['type_paiement']) : '';
        $numTable    = isset($orderHeader['num_table']) ? trim((string)$orderHeader['num_table']) : '0';
        $biper       = isset($orderHeader['biper']) ? (int)$orderHeader['biper'] : 0;
        $isDuplicata = !empty($orderHeader['is_duplicata']);
        $dateTicket  = !empty($orderHeader['date_ticket']) ? (string)$orderHeader['date_ticket'] : date('d/m/Y H:i:s');
        $dateOrigine = !empty($orderHeader['date_origine']) ? (string)$orderHeader['date_origine'] : date('d/m/Y');
        $modeTxt = ($numTable !== '0' && $numTable !== '') ? ('Table. ' . $numTable) : 'A emporter';
        $out = "";
        $out .= $ESC . "@";                  // Init printer
        $out .= $ESC . "t" . chr(16);        // Page de code WPC1252
        $out .= $ESC . "a" . chr(1);
        $out .= $ESC . "E" . chr(1);
        $out .= \Pos\Core\Config::getInstance()->getNomEntreprise() . "\n";
        if ($isDuplicata) {
            $out .= $this->toCp1252("DUPLICATA du " . $dateOrigine) . "\n";
        }
        $out .= $ESC . "E" . chr(0);
        $out .= "\n";
        $out .= $this->buildLogoAndTicketRow('pos/photos/logo_facture.jpg', $ticket, 384);
        $out .= "\n";
        $out .= $ESC . "a" . chr(0);
        $out .= sprintf("%-24s %23s\n", $this->toCp1252("POINT DE VENTE : " . $pv), $this->toCp1252($dateTicket));
        $out .= sprintf("%-24s %23s\n", $this->toCp1252("Caissier :"), $this->toCp1252("Caisse " . $caisse));
        if ($caissier !== '') {
            $out .= sprintf("%-24s %23s\n", $this->toCp1252(substr($caissier, 0, 24)), $this->toCp1252($modeTxt));
        } else {
            $out .= sprintf("%-24s %23s\n", "", $this->toCp1252($modeTxt));
        }
        if ($vendeur !== '') {
            $out .= sprintf("%-24s %23s\n", $this->toCp1252("Serveur : " . substr($vendeur, 0, 14)), "");
        }
        if ($paiement !== '') {
            $out .= sprintf("%-24s %23s\n", "", $this->toCp1252("Payé en " . $paiement));
        }
        $out .= str_repeat("-", 48) . "\n";
        $out .= $ESC . "E" . chr(1);
        $out .= sprintf("%-20s %10s %4s %11s\n", $this->toCp1252("Désignation"), "P.U", $this->toCp1252("Qté"), "Montant");
        $out .= $ESC . "E" . chr(0);
        $out .= str_repeat("-", 48) . "\n";
        foreach ($orderLines as $l) {
            $designFull = $this->toCp1252(trim((string)$l['design_article']));
            $line1 = substr($designFull, 0, 20);
            $rest  = substr($designFull, 20);
            $pu    = number_format((float)$l['Pu'], 2, '.', ',');
            $qte   = (string)$l['quantite'];
            $tot   = number_format((float)$l['montant'], 2, '.', ',');
            $out .= sprintf("%-20s %10s %4s %11s\n", $line1, $pu, $qte, $tot);
            // substr() ne doit pas renvoyer false quand la désignation tient sur 20 caractères.
            if ($rest !== false && $rest !== '') {
                $out .= substr($rest, 0, 48) . "\n";
            }
        }
        $out .= str_repeat("-", 48) . "\n";
        $netTxt = number_format((float)$orderHeader['montant_total'], 2, '.', ',') . " Ar";
        $out .= $ESC . "E" . chr(1);
        $out .= sprintf("%18s %-14s %14s\n", "", $this->toCp1252("Net à payer"), $netTxt);
        $out .= $ESC . "E" . chr(0);
        $out .= "\n";
        $out .= $GS . "!" . chr(0x11);
        $out .= $ESC . "E" . chr(1);
        $out .= "Beeper " . $biper . "\n";
        $out .= $GS . "!" . chr(0x00);
        $out .= $ESC . "E" . chr(0);
        $out .= "\n";
        $out .= $ESC . "a" . chr(2);
        $out .= $ESC . "E" . chr(1);
        $out .= $this->toCp1252("Merci de votre visite\n");
        $out .= $this->toCp1252("A bientot\n");
        $out .= $ESC . "E" . chr(0);
        $out .= $ESC . "a" . chr(0);
        $out .= "\n\n\n\n\n";
        $out .= $GS . "V" . chr(1);          // Coupure papier partielle
        return $out;
    }
    /**
     * Filtre les lignes d'articles appartenant à la famille GLACE (ou familles personnalisées)
     */
    private function filterIceCreamLines($orderLines, array $families = ['GLACE', 'GLACES'])
    {
        $allowed = array_map(static function ($f) {
            return strtoupper(trim((string)$f));
        }, $families);
        $filtered = [];
        foreach ($orderLines as $line) {
            $familleRaw = isset($line['famille']) ? $line['famille']
                : (isset($line['famille_article']) ? $line['famille_article']
                : (isset($line['code_famille']) ? $line['code_famille']
                : (isset($line['categorie']) ? $line['categorie'] : '')));
            $familleUpper = strtoupper(trim((string)$familleRaw));
            $designUpper  = strtoupper(trim((string)(isset($line['design_article']) ? $line['design_article'] : '')));
            $matchFamille = ($familleUpper !== '' && (in_array($familleUpper, $allowed, true) || strpos($familleUpper, 'GLACE') !== false));
            $matchDesign  = ($familleUpper === '' && strpos($designUpper, 'GLACE') !== false);
            if ($matchFamille || $matchDesign) {
                $filtered[] = $line;
            }
        }
        return $filtered;
    }
    /**
     * Génère un bon de commande dédié à la famille GLACE (80mm ESC/POS, 48 colonnes).
     * Retourne une chaîne vide si aucun article GLACE n'est présent dans la commande.
     */
    public function buildIceCreamOrder($orderHeader, $orderLines, array $families = ['GLACE', 'GLACES'])
    {
        $iceCreamLines = $this->filterIceCreamLines($orderLines, $families);
        if (empty($iceCreamLines)) {
            return '';
        }
        $donnees = TicketModeles::donneesCommande($orderHeader, $iceCreamLines, 'GLACE', false);
        $modele = TicketModeles::rendre('boisson', $donnees);
        if ($modele === null) {
            $modele = TicketsPro::bon('GLACE', $donnees);
        }
        if ($modele !== null) {
            return $modele;
        }
        $ESC = "\x1b";
        $GS  = "\x1d";
        $ticket   = isset($orderHeader['num_ticket']) && $orderHeader['num_ticket'] !== ''
            ? (string)$orderHeader['num_ticket']
            : (string)(isset($orderHeader['num_piece']) ? $orderHeader['num_piece'] : '');
        $numTable = trim((string)(isset($orderHeader['num_table']) ? $orderHeader['num_table'] : '0'));
        $modeTxt  = ($numTable !== '0' && $numTable !== '') ? ('Table ' . $numTable) : 'A emporter';
        $biper    = isset($orderHeader['biper']) ? (int)$orderHeader['biper'] : 0;
        $dateStr  = !empty($orderHeader['date_ticket']) ? (string)$orderHeader['date_ticket'] : date('d/m/Y H:i:s');
        $out = "";
        $out .= $ESC . "@";
        $out .= $ESC . "t" . chr(16);        // Page de code WPC1252
        $out .= $ESC . "a" . chr(1);
        $out .= $GS . "!" . chr(0x11);
        $out .= $ESC . "E" . chr(1);
        $out .= "BON GLACE\n";
        $out .= $GS . "!" . chr(0x00);
        $out .= $ESC . "E" . chr(0);
        $out .= $this->toCp1252("Ticket N° : " . $ticket . " | " . $modeTxt) . "\n";
        $out .= $this->toCp1252($dateStr) . "\n";
        if ($biper > 0) {
            $out .= $ESC . "E" . chr(1);
            $out .= "Beeper " . $biper . "\n";
            $out .= $ESC . "E" . chr(0);
        }
        $out .= str_repeat("-", 48) . "\n";
        $out .= $ESC . "a" . chr(0);
        $totalArticles = 0;
        foreach ($iceCreamLines as $l) {
            $qteNum  = (float)(isset($l['quantite']) ? $l['quantite'] : 0);
            $totalArticles += $qteNum;
            $qteStr = str_pad((string)$l['quantite'], 4, " ", STR_PAD_LEFT);
            $design = $this->toCp1252(trim((string)(isset($l['design_article']) ? $l['design_article'] : '')));
            $out .= $ESC . "E" . chr(1);
            $out .= sprintf("%s %s\n", $qteStr, substr($design, 0, 42));
            $out .= $ESC . "E" . chr(0);
            if (strlen($design) > 42) {
                $out .= "     " . substr($design, 42, 42) . "\n";
            }
            if (!empty($l['commentaire'])) {
                $comment = $this->toCp1252(trim((string)$l['commentaire']));
                $out .= "   > " . substr($comment, 0, 43) . "\n";
            }
        }
        $out .= str_repeat("-", 48) . "\n";
        $out .= $this->toCp1252(sprintf("Total articles GLACE : %s\n", (string)$totalArticles));
        $out .= "\n\n\n";
        $out .= $GS . "V" . chr(1);          // Coupure papier partielle
        return $out;
    }
    /**
     * Génère un ticket cuisine (sans prix) 80mm ESC/POS.
     */
    public function buildKitchenTicket($orderHeader, $orderLines)
    {
        $ESC = "\x1b";
        $GS  = "\x1d";
        $out = "";
        $out .= $ESC . "@";
        $out .= $ESC . "t" . chr(16);
        $out .= $ESC . "a" . chr(1);
        $out .= $ESC . "E" . chr(1);
        $out .= "CUISINE\n";
        $out .= $ESC . "E" . chr(0);
        $out .= "Table : " . (isset($orderHeader['num_table']) ? $orderHeader['num_table'] : '') . "\n";
        $out .= "Ticket N : " . (isset($orderHeader['num_piece']) ? $orderHeader['num_piece'] : '') . "\n";
        $out .= str_repeat("-", 48) . "\n";
        $out .= $ESC . "a" . chr(0);
        foreach ($orderLines as $l) {
            $design = substr($this->toCp1252($l['design_article']), 0, 40);
            $qte    = str_pad($l['quantite'], 4, " ", STR_PAD_LEFT);
            $out .= sprintf("%s %s\n", $qte, $design);
            if (!empty($l['commentaire'])) {
                $out .= "   > " . substr($this->toCp1252($l['commentaire']), 0, 40) . "\n";
            }
        }
        $out .= str_repeat("-", 48) . "\n\n\n";
        $out .= $GS . "V" . chr(1);
        return $out;
    }
}