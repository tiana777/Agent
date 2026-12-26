<?php
namespace Pos\Services;

/**
 * Petit outil de dessin pour les tickets 80 mm : 576 points de large, noir et blanc, hauteur qui grandit toute seule.
 * Les tickets de l'application (vente, addition, bons, rapport de caisse) sont dessinés avec lui, puis envoyés
 * à l'imprimante comme une image (même chemin que les modèles de l'éditeur de tickets).
 */
class TicketCanvas
{
    const W = 576;
    const MARGE = 20;

    public $y = 10;
    private $img;
    private $hauteur;
    private $noir;
    private $blanc;

    public function __construct()
    {
        $this->nouvelle(1400);
    }

    private function nouvelle($h)
    {
        $img = imagecreatetruecolor(self::W, $h);
        $this->blanc = imagecolorallocate($img, 255, 255, 255);
        $this->noir = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, self::W, $h, $this->blanc);
        if ($this->img) {
            imagecopy($img, $this->img, 0, 0, 0, 0, self::W, $this->hauteur);
            imagedestroy($this->img);
        }
        $this->img = $img;
        $this->hauteur = $h;
    }

    private function assurer($bas)
    {
        if ($bas + 60 > $this->hauteur) {
            $this->nouvelle(max($bas + 60, $this->hauteur * 2));
        }
    }

    public function espace($dy)
    {
        $this->y += $dy;
        return $this;
    }

    private function police($gras)
    {
        return TicketModeles::police('Arial', $gras, false);
    }

    public function largeurTexte($txt, $px, $gras = false)
    {
        return TicketModeles::largeur((string)$txt, $this->police($gras), $px);
    }

    /** Texte dont le haut est à $y, le bord gauche à $x (alignement fait par l'appelant). */
    public function ecrire($txt, $x, $y, $px, $gras = false, $blanc = false)
    {
        $txt = (string)$txt;
        if ($txt === '') {
            return;
        }
        $this->assurer($y + $px * 1.4);
        imagettftext($this->img, $px * TicketModeles::PT, 0, (int)round($x), (int)round($y + $px * 0.82),
            $blanc ? $this->blanc : $this->noir, $this->police($gras), $txt);
    }

    public function decouper($txt, $px, $gras, $largeur)
    {
        return TicketModeles::decouper(trim((string)$txt), $this->police($gras), $px, $largeur);
    }

    /** Une ligne de texte alignée ('g', 'c', 'd') entre deux bords ; fait avancer le curseur. */
    public function ligneTexte($txt, $px, $gras = false, $align = 'g', $x0 = self::MARGE, $x1 = null, $interligne = 1.3)
    {
        $x1 = $x1 === null ? self::W - self::MARGE : $x1;
        $w = $this->largeurTexte($txt, $px, $gras);
        $x = $align === 'c' ? $x0 + ($x1 - $x0 - $w) / 2 : ($align === 'd' ? $x1 - $w : $x0);
        $this->ecrire($txt, $x, $this->y, $px, $gras);
        $this->y += (int)round($px * $interligne);
        return $this;
    }

    /** Texte long coupé à la largeur ; renvoie le nombre de lignes. */
    public function paragraphe($txt, $px, $gras = false, $align = 'g', $x0 = self::MARGE, $x1 = null, $interligne = 1.3)
    {
        $x1 = $x1 === null ? self::W - self::MARGE : $x1;
        $lignes = $this->decouper($txt, $px, $gras, $x1 - $x0);
        foreach ($lignes as $l) {
            $this->ligneTexte($l, $px, $gras, $align, $x0, $x1, $interligne);
        }
        return count($lignes);
    }

    /** Gauche et droite sur la même ligne (le texte de droite est collé au bord). */
    public function deuxColonnes($g, $d, $px, $gras = false, $grasDroite = null)
    {
        $grasDroite = $grasDroite === null ? $gras : $grasDroite;
        $this->ecrire($g, self::MARGE, $this->y, $px, $gras);
        $this->ecrire($d, self::W - self::MARGE - $this->largeurTexte($d, $px, $grasDroite), $this->y, $px, $grasDroite);
        $this->y += (int)round($px * 1.3);
        return $this;
    }

    public function trait($epaisseur = 2, $pointille = false, $x0 = self::MARGE, $x1 = null)
    {
        $x1 = $x1 === null ? self::W - self::MARGE : $x1;
        $this->assurer($this->y + $epaisseur + 4);
        if ($pointille) {
            for ($x = $x0; $x < $x1; $x += 8) {
                imagefilledrectangle($this->img, $x, $this->y, min($x + 3, $x1), $this->y + $epaisseur - 1, $this->noir);
            }
        } else {
            imagefilledrectangle($this->img, $x0, $this->y, $x1, $this->y + $epaisseur - 1, $this->noir);
        }
        $this->y += $epaisseur;
        return $this;
    }

    /** Bandeau noir pleine largeur avec un titre blanc centré (ou aligné). */
    public function bandeau($txt, $px, $align = 'c', $droite = '')
    {
        $h = (int)round($px * 1.55);
        $this->assurer($this->y + $h);
        imagefilledrectangle($this->img, 0, $this->y, self::W, $this->y + $h - 1, $this->noir);
        $ty = $this->y + ($h - $px) / 2 - $px * 0.04;
        $w = $this->largeurTexte($txt, $px, true);
        $x = $align === 'c' ? (self::W - $w) / 2 : self::MARGE;
        $this->ecrire($txt, $x, $ty, $px, true, true);
        if ($droite !== '') {
            $this->ecrire($droite, self::W - self::MARGE - $this->largeurTexte($droite, $px, true), $ty, $px, true, true);
        }
        $this->y += $h;
        return $this;
    }

    /** Cadre arrondi autour d'un texte centré, grand (numéro de table, beeper…). */
    public function cadreTexte($txt, $px, $epaisseur = 4, $plein = false)
    {
        $h = (int)round($px * 1.6);
        $this->assurer($this->y + $h);
        $x0 = self::MARGE;
        $x1 = self::W - self::MARGE;
        $this->rectArrondi($x0, $this->y, $x1, $this->y + $h - 1, 14, $epaisseur, $plein);
        $w = $this->largeurTexte($txt, $px, true);
        $this->ecrire($txt, ($x0 + $x1 - $w) / 2, $this->y + ($h - $px) / 2 - $px * 0.04, $px, true, $plein);
        $this->y += $h;
        return $this;
    }

    public function rectArrondi($x0, $y0, $x1, $y1, $r, $epaisseur = 3, $plein = false)
    {
        $c = $this->noir;
        $this->assurer($y1);
        if ($plein) {
            imagefilledrectangle($this->img, $x0 + $r, $y0, $x1 - $r, $y1, $c);
            imagefilledrectangle($this->img, $x0, $y0 + $r, $x1, $y1 - $r, $c);
            foreach ([[$x0 + $r, $y0 + $r], [$x1 - $r, $y0 + $r], [$x0 + $r, $y1 - $r], [$x1 - $r, $y1 - $r]] as $p) {
                imagefilledellipse($this->img, $p[0], $p[1], $r * 2, $r * 2, $c);
            }
            return;
        }
        // Cadre = forme noire pleine, puis la même forme en blanc, réduite de l'épaisseur du trait.
        $this->rectArrondi($x0, $y0, $x1, $y1, $r, 0, true);
        $e = $epaisseur;
        $r2 = max(1, $r - $e);
        $blanc = $this->blanc;
        imagefilledrectangle($this->img, $x0 + $e + $r2, $y0 + $e, $x1 - $e - $r2, $y1 - $e, $blanc);
        imagefilledrectangle($this->img, $x0 + $e, $y0 + $e + $r2, $x1 - $e, $y1 - $e - $r2, $blanc);
        foreach ([[$x0 + $e + $r2, $y0 + $e + $r2], [$x1 - $e - $r2, $y0 + $e + $r2], [$x0 + $e + $r2, $y1 - $e - $r2], [$x1 - $e - $r2, $y1 - $e - $r2]] as $p) {
            imagefilledellipse($this->img, $p[0], $p[1], $r2 * 2, $r2 * 2, $blanc);
        }
    }

    /** Rectangle noir plein avec deux textes blancs (gauche, droite) : le total. */
    public function blocTotal($g, $d, $pxG, $pxD)
    {
        $h = (int)round(max($pxG, $pxD) * 1.7);
        $this->assurer($this->y + $h);
        $this->rectArrondi(self::MARGE, $this->y, self::W - self::MARGE, $this->y + $h - 1, 12, 3, true);
        $this->ecrire($g, self::MARGE + 16, $this->y + ($h - $pxG) / 2 - $pxG * 0.04, $pxG, true, true);
        $this->ecrire($d, self::W - self::MARGE - 16 - $this->largeurTexte($d, $pxD, true), $this->y + ($h - $pxD) / 2 - $pxD * 0.04, $pxD, true, true);
        $this->y += $h;
        return $this;
    }

    /** Image (logo) redimensionnée à la hauteur voulue ; renvoie [largeur, hauteur] ou null. */
    public function logo($fichier, $x, $y, $hauteurMax)
    {
        if (!is_file($fichier)) {
            return null;
        }
        $src = @imagecreatefromstring((string)@file_get_contents($fichier));
        if (!$src) {
            return null;
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $h = min($hauteurMax, $sh);
        $w = (int)round($sw * $h / $sh);
        $this->assurer($y + $h);
        imagecopyresampled($this->img, $src, (int)$x, (int)$y, 0, 0, $w, $h, $sw, $sh);
        imagedestroy($src);
        return [$w, $h];
    }

    /** Image 1 bit prête pour l'imprimante : [bits, octetsParLigne, hauteur]. */
    public function bits($marge = 24)
    {
        $h = max(20, $this->y + $marge);
        $bpl = (int)(self::W / 8);
        $bits = str_repeat("\0", $bpl * $h);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < self::W; $x++) {
                if ((imagecolorat($this->img, $x, $y) & 0xFF) < 150) {
                    $i = $y * $bpl + ($x >> 3);
                    $bits[$i] = chr(ord($bits[$i]) | (0x80 >> ($x & 7)));
                }
            }
        }
        return [$bits, $bpl, $h];
    }

    public function escpos()
    {
        list($bits, $bpl, $h) = $this->bits();
        return TicketModeles::escpos($bits, $bpl, $h);
    }
}
