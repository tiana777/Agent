<?php
/**
 * POS - Connexion bootstrap et paramètres opérationnels chargés depuis SQL Server.
 */
namespace Pos\Core;
class Config
{
    private static $instance = null;
    private $server = '.\\SQLEXPRESS01';
    private $database = 'POS';
    private $pointDeVente = '';
    private $tables = [];
    private $initialTicket = [];
    private $bippers = [];
    private $serveurs = [];
    private $settingsLoaded = false;
    private $projectRoot = null;
    private $phpBinary = 'php86/php.exe';
    private $wwwRoot = 'www';
    private $logDir = 'log';
    private $tempDir = null;
    private $printers = [];
    private $serverHost = '127.0.0.1';
    private $serverPort = 7777;
    private $jwtSecret = '';
    private $entreprise = ['nom' => 'POS', 'ville' => '', 'adresse' => '', 'telephone' => '', 'nif' => '', 'stat' => ''];
    public $currency = 'Ar';
    public $locale = 'fr_MG';
    public $timezone = 'Indian/Antananarivo';
    private function __construct()
    {
        date_default_timezone_set($this->timezone);
    }
    public function loadFromConnection($connection)
    {
        if ($this->settingsLoaded) {
            return true;
        }
        $rows = [];
        if ($connection instanceof \PDO) {
            $statement = $connection->query(
                'SELECT config_key, config_value FROM dbo.parametres'
            );
            if ($statement === false) {
                error_log('[POS CONFIG] SQL settings query failed.');
                return false;
            }
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        } elseif (function_exists('sqlsrv_query')) {
            $statement = sqlsrv_query(
                $connection,
                'SELECT config_key, config_value FROM dbo.parametres'
            );
            if ($statement === false) {
                error_log('[POS CONFIG] SQL settings query failed: ' . print_r(sqlsrv_errors(), true));
                return false;
            }
            while (($row = sqlsrv_fetch_array($statement, SQLSRV_FETCH_ASSOC)) !== null) {
                if ($row === false) {
                    sqlsrv_free_stmt($statement);
                    error_log('[POS CONFIG] SQL settings could not be read.');
                    return false;
                }
                $rows[] = $row;
            }
            sqlsrv_free_stmt($statement);
        } else {
            error_log('[POS CONFIG] No supported database driver is available.');
            return false;
        }
        $values = [];
        foreach ($rows as $row) {
            $values[strtolower(trim($row['config_key']))] = trim((string)$row['config_value']);
        }
        $required = ['point_de_vente', 'tables', 'initial_ticket', 'bippers', 'serveurs'];
        foreach ($required as $key) {
            if (!isset($values[$key]) || $values[$key] === '') {
                error_log('[POS CONFIG] Required setting is missing: ' . $key);
                return false;
            }
        }
        if (!ctype_digit($values['point_de_vente']) || (int)$values['point_de_vente'] < 1) {
            error_log('[POS CONFIG] Point de vente is invalid.');
            return false;
        }
        $tables = $this->parsePairs($values['tables'], false);
        $initialTicket = $this->parsePairs($values['initial_ticket'], false);
        $bippers = $this->parsePairs($values['bippers'], true);
        $serveurs = array_map('trim', explode(',', $values['serveurs']));
        if ($initialTicket !== false) {
            foreach ($initialTicket as $prefix) {
                if (strlen($prefix) !== 1) {
                    $initialTicket = false;
                    break;
                }
            }
        }
        if (in_array('', $serveurs, true)) {
            $serveurs = [];
        }
        if ($tables === false || $initialTicket === false || $bippers === false
            || count($serveurs) === 0) {
            error_log('[POS CONFIG] One or more list settings are empty or malformed.');
            return false;
        }
        // Imprimantes : valeurs de l'écran Configuration (base). Priorité : variable d'environnement (tests),
        // puis base, puis config.json (repli uniquement si la base ne contient pas la valeur).
        foreach (['cash' => 'printer_cash', 'pizza' => 'printer_pizza', 'cook' => 'printer_cook'] as $cle => $cleBase) {
            $envVar = getenv('POS_PRINTER_' . strtoupper($cle));
            if ($envVar !== false && $envVar !== '') {
                continue;
            }
            if (isset($values[$cleBase]) && $values[$cleBase] !== '') {
                $this->printers[$cle] = $values[$cleBase];
            }
        }
        $this->pointDeVente = $values['point_de_vente'];
        $this->tables = $tables;
        $this->initialTicket = $initialTicket;
        $this->bippers = $bippers;
        $this->serveurs = $serveurs;
        $this->settingsLoaded = true;
        $this->chargerEntreprise($connection);
        return true;
    }
    /**
     * Référence de l'entreprise (table dbo.entreprise, une seule ligne). Une table absente ou vide
     * n'empêche pas l'application de démarrer : les valeurs par défaut restent en place.
     */
    private function chargerEntreprise($connection)
    {
        $sql = 'SELECT nom, ville, adresse, telephone, nif, stat FROM dbo.entreprise WHERE id = 1';
        $row = null;
        if ($connection instanceof \PDO) {
            $st = @$connection->query($sql);
            $row = $st ? $st->fetch(\PDO::FETCH_ASSOC) : null;
        } elseif (function_exists('sqlsrv_query')) {
            $st = @sqlsrv_query($connection, $sql);
            if ($st) {
                $row = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC);
                sqlsrv_free_stmt($st);
            }
        }
        if (is_array($row)) {
            foreach ($this->entreprise as $cle => $defaut) {
                if (isset($row[$cle]) && trim((string)$row[$cle]) !== '') {
                    $this->entreprise[$cle] = trim((string)$row[$cle]);
                }
            }
        }
    }
    /** Référence de l'entreprise : nom, ville, adresse, telephone, nif, stat. */
    public function getEntreprise()
    {
        return $this->entreprise;
    }
    public function getNomEntreprise()
    {
        return $this->entreprise['nom'];
    }
    private function parsePairs($value, $allowText)
    {
        $out = [];
        foreach (explode(',', $value) as $chunk) {
            $parts = explode('/', trim($chunk), 2);
            if (count($parts) !== 2) {
                return false;
            }
            $key = trim($parts[0]);
            $item = trim($parts[1]);
            if ($key === '' || !ctype_digit($key) || $item === ''
                || (!$allowText && !ctype_digit($item))
                || ($allowText && strpos($item, '/') !== false)) {
                return false;
            }
            $key = (string)(int)$key;
            if (isset($out[$key])) return false;
            $out[$key] = $item;
        }
        return count($out) > 0 ? $out : false;
    }
    private function requireSettings()
    {
        if (!$this->settingsLoaded) {
            throw new \RuntimeException('Les paramètres POS ne sont pas chargés depuis la base.');
        }
    }
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
            self::loadFromFile(null);
        }
        return self::$instance;
    }
    /**
     * Détecte la racine du projet en remontant depuis __DIR__ jusqu'à trouver config.json.
     * Utilise POS_ROOT si défini.
     */
    private static function detectRoot()
    {
        $envRoot = getenv('POS_ROOT');
        if ($envRoot !== false && $envRoot !== '' && file_exists($envRoot . DIRECTORY_SEPARATOR . 'config.json')) {
            return $envRoot;
        }
        $dir = dirname(__DIR__); // src
        do {
            if (file_exists($dir . DIRECTORY_SEPARATOR . 'config.json')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        } while (true);
        return dirname(dirname(__DIR__));
    }
    public static function loadFromFile($projectRoot = null)
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        $instance = self::$instance;
        if ($projectRoot === null) {
            $projectRoot = self::detectRoot();
        }
        $instance->projectRoot = $projectRoot;
        $configFile = $projectRoot . DIRECTORY_SEPARATOR . 'config.json';
        $data = [];
        if (file_exists($configFile)) {
            $json = @file_get_contents($configFile);
            if ($json !== false) {
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                } else {
                    error_log('[POS CONFIG] config.json invalide, valeurs par défaut utilisées.');
                }
            }
        } else {
            error_log('[POS CONFIG] config.json introuvable, valeurs par défaut utilisées.');
        }
        if (!empty($data['database']) && is_array($data['database'])) {
            $db = $data['database'];
            if (isset($db['server']) && $db['server'] !== '') {
                $instance->server = $db['server'];
            }
            if (isset($db['database']) && $db['database'] !== '') {
                $instance->database = $db['database'];
            }
        }
        $envServer = getenv('POS_DB_SERVER');
        if ($envServer !== false && $envServer !== '') {
            $instance->server = $envServer;
        }
        $envDb = getenv('POS_DB_NAME');
        if ($envDb !== false && $envDb !== '') {
            $instance->database = $envDb;
        }
        if (!empty($data['paths']) && is_array($data['paths'])) {
            $paths = $data['paths'];
            if (isset($paths['phpBinary']) && $paths['phpBinary'] !== '') {
                $instance->phpBinary = $paths['phpBinary'];
            }
            if (isset($paths['wwwRoot']) && $paths['wwwRoot'] !== '') {
                $instance->wwwRoot = $paths['wwwRoot'];
            }
            if (isset($paths['logDir']) && $paths['logDir'] !== '') {
                $instance->logDir = $paths['logDir'];
            }
            if (isset($paths['tempDir'])) {
                $instance->tempDir = $paths['tempDir'];
            }
        }
        $envPhp = getenv('POS_PHP_BIN');
        if ($envPhp !== false && $envPhp !== '') {
            $instance->phpBinary = $envPhp;
        }
        $envWww = getenv('POS_WWW_ROOT');
        if ($envWww !== false && $envWww !== '') {
            $instance->wwwRoot = $envWww;
        }
        $envLog = getenv('POS_LOG_DIR');
        if ($envLog !== false && $envLog !== '') {
            $instance->logDir = $envLog;
        }
        $instance->printers = [
            'cash' => 'CashPrinter',
            'pizza' => 'PizzaPrinter',
            'cook' => 'CookPrinter',
        ];
        if (!empty($data['printers']) && is_array($data['printers'])) {
            $printers = $data['printers'];
            if (isset($printers['cash']) && $printers['cash'] !== '') {
                $instance->printers['cash'] = $printers['cash'];
            }
            if (isset($printers['pizza']) && $printers['pizza'] !== '') {
                $instance->printers['pizza'] = $printers['pizza'];
            }
            if (isset($printers['cook']) && $printers['cook'] !== '') {
                $instance->printers['cook'] = $printers['cook'];
            }
        }
        $envCash = getenv('POS_PRINTER_CASH');
        if ($envCash !== false && $envCash !== '') {
            $instance->printers['cash'] = $envCash;
        }
        $envPizza = getenv('POS_PRINTER_PIZZA');
        if ($envPizza !== false && $envPizza !== '') {
            $instance->printers['pizza'] = $envPizza;
        }
        $envCook = getenv('POS_PRINTER_COOK');
        if ($envCook !== false && $envCook !== '') {
            $instance->printers['cook'] = $envCook;
        }
        // Secret de signature JWT : variable d'environnement POS_JWT_SECRET prioritaire, sinon auth.jwtSecret de config.json
        if (!empty($data['auth']) && is_array($data['auth']) && isset($data['auth']['jwtSecret'])) {
            $instance->jwtSecret = (string)$data['auth']['jwtSecret'];
        }
        $envJwt = getenv('POS_JWT_SECRET');
        if ($envJwt !== false && $envJwt !== '') {
            $instance->jwtSecret = $envJwt;
        }
        if (!empty($data['server']) && is_array($data['server'])) {
            $srv = $data['server'];
            if (isset($srv['host']) && $srv['host'] !== '') {
                $instance->serverHost = $srv['host'];
            }
            if (isset($srv['port'])) {
                $instance->serverPort = (int)$srv['port'];
            }
        }
        $envHost = getenv('POS_HOST');
        if ($envHost !== false && $envHost !== '') {
            $instance->serverHost = $envHost;
        }
        $envPort = getenv('POS_PORT');
        if ($envPort !== false && $envPort !== '') {
            $instance->serverPort = (int)$envPort;
        }
    }
    public function getWorkDate()
    {
        return null;
    }
    public function getWorkDateFilter($dateColumn = 'date_commande')
    {
        return "CONVERT(DATE, {$dateColumn}, 103) = CONVERT(DATE, GETDATE(), 103)";
    }
    public function getWorkDateParam()
    {
        return [];
    }
    public function getProjectRoot()
    {
        return $this->projectRoot;
    }
    public function getPhpBinary()
    {
        if ($this->projectRoot !== null) {
            return $this->projectRoot . DIRECTORY_SEPARATOR . $this->phpBinary;
        }
        return $this->phpBinary;
    }
    public function getWwwRoot()
    {
        if ($this->projectRoot !== null) {
            return $this->projectRoot . DIRECTORY_SEPARATOR . $this->wwwRoot;
        }
        return $this->wwwRoot;
    }
    public function getLogDir()
    {
        $dir = null;
        if ($this->projectRoot !== null) {
            $dir = $this->projectRoot . DIRECTORY_SEPARATOR . $this->logDir;
        } else {
            $dir = $this->logDir;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }
    public function getTempDir()
    {
        if ($this->tempDir !== null) {
            if ($this->projectRoot !== null) {
                return $this->projectRoot . DIRECTORY_SEPARATOR . $this->tempDir;
            }
            return $this->tempDir;
        }
        return sys_get_temp_dir();
    }
    public function getPrinter($key)
    {
        if (isset($this->printers[$key]) && $this->printers[$key] !== '') {
            return $this->printers[$key];
        }
        return 'CashPrinter';
    }
    public function getServerHost()
    {
        return $this->serverHost;
    }
    public function getServerPort()
    {
        return $this->serverPort;
    }
    public function getJwtSecret()
    {
        return $this->jwtSecret;
    }
    public function getServer()
    {
        return $this->server;
    }
    public function getDatabase()
    {
        return $this->database;
    }
    public function getPointDeVente()
    {
        $this->requireSettings();
        return $this->pointDeVente;
    }
    public function getTables()
    {
        $this->requireSettings();
        return $this->tables;
    }
    public function getInitialTicket()
    {
        $this->requireSettings();
        return $this->initialTicket;
    }
    public function getBippers()
    {
        $this->requireSettings();
        return $this->bippers;
    }
    public function getServeurs()
    {
        $this->requireSettings();
        return $this->serveurs;
    }
}