<?php
/**
 * POS - Gestionnaire de Base de Données Sécurisé (Modern Architecture)
 * PHP 8.2+ / SQL Server
 */
namespace Pos\Core;
class Database
{
    private static $instance = null;
    private $conn = null;
    private $pdo = null;
    private $server;
    private $database;
    private $inTransaction = false;
    private function __construct()
    {
        $config = Config::getInstance();
        $this->server = $config->getServer();
        $this->database = $config->getDatabase();
        if (function_exists('sqlsrv_connect')) {
            $connectionInfo = [
                'Database'     => $this->database,
                'CharacterSet' => 'UTF-8',
                // ODBC Driver 18 chiffre par défaut : le serveur SQL du poste est local, son certificat est auto-signé.
                'TrustServerCertificate' => true
            ];
            $nativeConnection = @sqlsrv_connect($this->server, $connectionInfo);
            $this->conn = $nativeConnection !== false ? $nativeConnection : null;
        }
        if (class_exists('PDO') && in_array('sqlsrv', \PDO::getAvailableDrivers())) {
            try {
                $dsn = "sqlsrv:Server=" . $this->server . ";Database=" . $this->database;
                $this->pdo = new \PDO($dsn, null, null, [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC
                ]);
            } catch (\Exception $e) {
                $this->pdo = null;
            }
        }
        $settingsConnection = $this->conn !== null ? $this->conn : $this->pdo;
        // Les migrations (database/migrate.php) tournent sur une base qui peut ne pas encore avoir ses tables
        // de configuration (ou les avoir sous leur ancien nom) : elles ne chargent pas les paramètres.
        if (!defined('POS_MIGRATION') && $settingsConnection !== null && !$config->loadFromConnection($settingsConnection)) {
            throw new \RuntimeException('Impossible de charger les paramètres POS depuis la base.');
        }
    }
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    public function getConnection()
    {
        return $this->conn;
    }
    public function getPdo()
    {
        return $this->pdo;
    }
    public function isConnected()
    {
        return ($this->pdo !== null) || ($this->conn !== null);
    }
    /**
     * Exécute une requête sécurisée avec paramètres
     */
    public function query($sql, $params = [])
    {
        if ($this->pdo !== null) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll();
        }
        if ($this->conn !== null) {
            $stmt = sqlsrv_query($this->conn, $sql, $params);
            if ($stmt === false) {
                return false;
            }
            $results = [];
            while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                $results[] = $row;
            }
            sqlsrv_free_stmt($stmt);
            return $results;
        }
        return false;
    }
    /**
     * Retourne la première ligne (ou null)
     */
    public function queryOne($sql, $params = [])
    {
        $rows = $this->query($sql, $params);
        if (is_array($rows) && count($rows) > 0) {
            return $rows[0];
        }
        return null;
    }
    /**
     * Exécute une commande INSERT / UPDATE / DELETE
     */
    public function execute($sql, $params = [])
    {
        if ($this->pdo !== null) {
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute($params);
        }
        if ($this->conn !== null) {
            $stmt = sqlsrv_query($this->conn, $sql, $params);
            if ($stmt === false) {
                return false;
            }
            sqlsrv_free_stmt($stmt);
            return true;
        }
        return false;
    }
    /**
     * Dernier identifiant inséré (PDO uniquement)
     */
    public function lastInsertId()
    {
        if ($this->pdo !== null) {
            return $this->pdo->lastInsertId();
        }
        return null;
    }
    public function beginTransaction()
    {
        if ($this->inTransaction) {
            return true;
        }
        if ($this->pdo !== null) {
            $this->inTransaction = $this->pdo->beginTransaction();
        } elseif ($this->conn !== null) {
            $this->inTransaction = sqlsrv_begin_transaction($this->conn);
        }
        return $this->inTransaction;
    }
    public function commit()
    {
        if (!$this->inTransaction) {
            return true;
        }
        if ($this->pdo !== null) {
            $this->pdo->commit();
        } elseif ($this->conn !== null) {
            sqlsrv_commit($this->conn);
        }
        $this->inTransaction = false;
        return true;
    }
    public function rollBack()
    {
        if (!$this->inTransaction) {
            return true;
        }
        if ($this->pdo !== null) {
            $this->pdo->rollBack();
        } elseif ($this->conn !== null) {
            sqlsrv_rollback($this->conn);
        }
        $this->inTransaction = false;
        return true;
    }
}