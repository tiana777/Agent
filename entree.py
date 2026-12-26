"""Saisie clavier avec ÉCHAP pour annuler, et appels longs interruptibles (Windows : msvcrt ; Linux/macOS : termios)."""
import sys
import threading
import time

try:
    import msvcrt
    WINDOWS = True
except ImportError:  # Linux / macOS
    msvcrt = None
    WINDOWS = False
    try:
        import select
        import termios
        import tty
    except ImportError:
        termios = None

ANNULE = object()  # valeur renvoyée quand l'utilisateur appuie sur Échap


def _interactif() -> bool:
    return sys.stdin.isatty() and sys.stdout.isatty()


def vider_clavier() -> None:
    """Jette les touches déjà tapées (évite qu'un vieil Échap annule la question suivante)."""
    if WINDOWS:
        while msvcrt.kbhit():
            msvcrt.getwch()


def echap_presse() -> bool:
    """True si Échap a été pressé (consomme les touches en attente)."""
    if WINDOWS:
        while msvcrt.kbhit():
            if msvcrt.getwch() == "\x1b":
                return True
        return False
    if termios and _interactif():
        fd = sys.stdin.fileno()
        ancien = termios.tcgetattr(fd)
        try:
            tty.setcbreak(fd)
            while select.select([sys.stdin], [], [], 0)[0]:
                if sys.stdin.read(1) == "\x1b":
                    return True
        finally:
            termios.tcsetattr(fd, termios.TCSADRAIN, ancien)
    return False


def lire(prompt_visible: str = "") -> object:
    """Lit une ligne. Retourne le texte, ou ANNULE si Échap. Ctrl+C lève KeyboardInterrupt. prompt_visible est affiché avant la saisie."""
    sys.stdout.write(prompt_visible)
    sys.stdout.flush()
    if not (WINDOWS and _interactif()):
        try:
            return input()
        except EOFError:
            return ""
    return _editer()


_historique = []
# Seconde moitié des touches spéciales Windows (précédées de \x00 ou \xe0)
GAUCHE, DROITE, HAUT, BAS, DEBUT, FIN, SUPPR, MOT_G, MOT_D = "K", "M", "H", "P", "G", "O", "S", "s", "t"


def _position() -> tuple:
    """(colonne du curseur, largeur de la fenêtre), et active les séquences de déplacement de la console."""
    import ctypes
    from ctypes import wintypes

    class Info(ctypes.Structure):
        _fields_ = [("taille", wintypes._COORD), ("curseur", wintypes._COORD), ("attr", wintypes.WORD),
                    ("fenetre", wintypes.SMALL_RECT), ("max", wintypes._COORD)]

    k = ctypes.windll.kernel32
    k.GetStdHandle.restype = wintypes.HANDLE
    h = wintypes.HANDLE(k.GetStdHandle(-11))
    mode = wintypes.DWORD()
    if k.GetConsoleMode(h, ctypes.byref(mode)):
        k.SetConsoleMode(h, mode.value | 0x0004)  # ENABLE_VIRTUAL_TERMINAL_PROCESSING
    i = Info()
    if not k.GetConsoleScreenBufferInfo(h, ctypes.byref(i)):
        return 0, 80
    return i.curseur.X, max(i.taille.X, 2)


def _touche() -> tuple:
    """Prochaine frappe : (code de touche spéciale ou None, caractère). Lit les événements bruts de la console, car
    msvcrt.getwch confond la lettre « à » avec le préfixe des flèches."""
    import ctypes
    from ctypes import wintypes

    class Touche(ctypes.Structure):
        _fields_ = [("enfoncee", wintypes.BOOL), ("repetitions", wintypes.WORD), ("vk", wintypes.WORD),
                    ("scan", wintypes.WORD), ("car", wintypes.WCHAR), ("etat", wintypes.DWORD)]

    class Evenement(ctypes.Structure):
        class Union(ctypes.Union):
            _fields_ = [("touche", Touche), ("reste", ctypes.c_byte * 16)]
        _fields_ = [("type", wintypes.WORD), ("u", Union)]

    k = ctypes.windll.kernel32
    k.GetStdHandle.restype = wintypes.HANDLE
    h = wintypes.HANDLE(k.GetStdHandle(-10))
    mode = wintypes.DWORD()
    k.GetConsoleMode(h, ctypes.byref(mode))
    k.SetConsoleMode(h, mode.value & ~0x0001)  # Ctrl+C arrive comme une touche pendant la saisie
    speciales = {0x25: GAUCHE, 0x27: DROITE, 0x26: HAUT, 0x28: BAS, 0x24: DEBUT, 0x23: FIN, 0x2E: SUPPR}
    try:
        e, n = Evenement(), wintypes.DWORD()
        while True:
            if not k.ReadConsoleInputW(h, ctypes.byref(e), 1, ctypes.byref(n)):
                raise KeyboardInterrupt
            t = e.u.touche
            if e.type != 1:
                continue
            if not t.enfoncee and not (t.vk == 0x12 and t.car != "\0"):  # Alt + pavé numérique : au relâchement
                continue
            if t.car != "\0":
                return None, t.car
            if t.vk in speciales:
                code = speciales[t.vk]
                if t.etat & 0x000C and code in (GAUCHE, DROITE):  # Ctrl
                    code = MOT_G if code == GAUCHE else MOT_D
                return code, ""
    finally:
        k.SetConsoleMode(h, mode.value)


def _editer() -> object:
    """Éditeur d'une ligne : flèches, Début/Fin, Ctrl+flèches, Suppr, historique, texte sur plusieurs lignes, Échap."""
    sys.stdout.flush()
    colonne, largeur = _position()
    texte, curseur, rang = [], 0, 0  # rang = ligne d'écran du curseur, comptée depuis le début de la saisie
    index, brouillon = len(_historique), []

    def afficher(pos):
        nonlocal rang
        s = "".join(texte)
        sortie = (f"\x1b[{rang}A" if rang else "") + f"\x1b[{colonne + 1}G\x1b[J" + s
        total = colonne + len(s)
        if s and total % largeur == 0:
            sortie += "\r\n"  # au bord droit, la console attend le caractère suivant pour passer à la ligne
        rang, col = divmod(colonne + pos, largeur)
        remonter = total // largeur - rang
        sortie += (f"\x1b[{remonter}A" if remonter else "") + f"\x1b[{col + 1}G"
        sys.stdout.write(sortie)
        sys.stdout.flush()

    while True:
        k, c = _touche()
        if c in ("\r", "\n"):
            afficher(len(texte))
            sys.stdout.write("\n")
            sys.stdout.flush()
            ligne = "".join(texte)
            if ligne.strip() and (not _historique or _historique[-1] != ligne):
                _historique.append(ligne)
            return ligne
        if c == "\x1b":
            afficher(len(texte))
            sys.stdout.write("\n")
            sys.stdout.flush()
            return ANNULE
        if c == "\x03":
            raise KeyboardInterrupt
        if k is not None:
            if k == GAUCHE:
                curseur = max(curseur - 1, 0)
            elif k == DROITE:
                curseur = min(curseur + 1, len(texte))
            elif k == DEBUT:
                curseur = 0
            elif k == FIN:
                curseur = len(texte)
            elif k == SUPPR:
                del texte[curseur:curseur + 1]
            elif k == MOT_G:
                curseur = len("".join(texte[:curseur]).rstrip().rpartition(" ")[0])
                curseur += 1 if curseur else 0
            elif k == MOT_D:
                suite = "".join(texte[curseur:])
                mot = suite.find(" ")
                curseur = len(texte) if mot < 0 else curseur + mot + 1
            elif k in (HAUT, BAS) and _historique:
                if index == len(_historique):
                    brouillon = texte[:]
                index = max(index - 1, 0) if k == HAUT else min(index + 1, len(_historique))
                texte = brouillon[:] if index == len(_historique) else list(_historique[index])
                curseur = len(texte)
        elif c == "\x08":
            if curseur:
                curseur -= 1
                del texte[curseur]
        elif c.isprintable():
            texte.insert(curseur, c)
            curseur += 1
        if not msvcrt.kbhit():  # texte collé : un seul réaffichage à la fin
            afficher(curseur)


def executer_annulable(fonction, *args, intervalle: float = 0.05):
    """Exécute fonction(*args) dans un thread ; renvoie son résultat, ou ANNULE si Échap est pressé avant la fin.
    Une exception levée par la fonction est relancée ici. (Le thread abandonné se termine seul, son résultat est ignoré.)"""
    sortie = {}

    def cible():
        try:
            sortie["v"] = fonction(*args)
        except BaseException as e:  # noqa: BLE001 - relancée dans le thread principal
            sortie["e"] = e

    vider_clavier()
    t = threading.Thread(target=cible, daemon=True)
    t.start()
    while t.is_alive():
        if echap_presse():
            return ANNULE
        time.sleep(intervalle)
    if "e" in sortie:
        raise sortie["e"]
    return sortie["v"]
