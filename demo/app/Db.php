<?php
declare(strict_types=1);

/** Conexión PDO (SQLite por defecto, MySQL si se configura) y esquema. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dsn = (string) Config::get('db_dsn');
        $pdo = new PDO($dsn, (string) Config::get('db_usuario') ?: null, (string) Config::get('db_clave') ?: null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (self::esSqlite($pdo)) {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
        self::migrar($pdo);
        return self::$pdo = $pdo;
    }

    public static function esSqlite(PDO $pdo): bool
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public static function ahora(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** Crea las tablas si faltan. Mismo SQL para SQLite y MySQL salvo la clave primaria. */
    public static function migrar(PDO $pdo): void
    {
        $pk = self::esSqlite($pdo) ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
        $pdo->exec("CREATE TABLE IF NOT EXISTS conversaciones (
            id $pk,
            token VARCHAR(64) NOT NULL UNIQUE,
            canal VARCHAR(20) NOT NULL DEFAULT 'web',
            estado VARCHAR(10) NOT NULL DEFAULT 'bot',
            creado VARCHAR(19) NOT NULL,
            actualizado VARCHAR(19) NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS mensajes (
            id $pk,
            conversacion_id INT NOT NULL,
            rol VARCHAR(12) NOT NULL,
            contenido TEXT NULL,
            texto TEXT NULL,
            creado VARCHAR(19) NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS registro (
            id $pk,
            conversacion_id INT NULL,
            tipo VARCHAR(30) NOT NULL,
            detalle TEXT NULL,
            creado VARCHAR(19) NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pacientes (
            id $pk,
            conversacion_id INT NOT NULL,
            nombre VARCHAR(80) NOT NULL,
            telefono VARCHAR(20) NOT NULL,
            cobertura VARCHAR(60) NOT NULL,
            creado VARCHAR(19) NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS turnos (
            id $pk,
            codigo VARCHAR(12) NOT NULL UNIQUE,
            conversacion_id INT NOT NULL,
            paciente_id INT NOT NULL,
            servicio_id VARCHAR(40) NOT NULL,
            profesional_id VARCHAR(40) NOT NULL,
            inicio VARCHAR(16) NOT NULL,
            fin VARCHAR(16) NOT NULL,
            estado VARCHAR(12) NOT NULL DEFAULT 'reservado',
            serie_id VARCHAR(12) NULL,
            fuera_de_horario INT NOT NULL DEFAULT 0,
            creado VARCHAR(19) NOT NULL,
            cancelado VARCHAR(19) NULL
        )");
        // Un casillero de 15 minutos por fila: la clave primaria impide el turno duplicado.
        $pdo->exec("CREATE TABLE IF NOT EXISTS ocupacion (
            profesional_id VARCHAR(40) NOT NULL,
            inicio VARCHAR(16) NOT NULL,
            turno_id INT NOT NULL,
            PRIMARY KEY (profesional_id, inicio)
        )");
        self::indice($pdo, 'idx_turnos_conv', 'turnos', 'conversacion_id, estado, inicio');
        self::indice($pdo, 'idx_turnos_inicio', 'turnos', 'inicio');
        self::indice($pdo, 'idx_ocupacion_turno', 'ocupacion', 'turno_id');
        self::indice($pdo, 'idx_mensajes_conv', 'mensajes', 'conversacion_id, id');
        self::indice($pdo, 'idx_mensajes_rol_creado', 'mensajes', 'rol, creado');
    }

    private static function indice(PDO $pdo, string $nombre, string $tabla, string $columnas): void
    {
        try {
            $pdo->exec("CREATE INDEX $nombre ON $tabla ($columnas)");
        } catch (PDOException) {
            // Ya existe: MySQL no tiene IF NOT EXISTS para índices.
        }
    }

    public static function registrar(?int $conversacionId, string $tipo, array $detalle): void
    {
        $sql = 'INSERT INTO registro (conversacion_id, tipo, detalle, creado) VALUES (?, ?, ?, ?)';
        self::pdo()->prepare($sql)->execute([
            $conversacionId, $tipo, json_encode($detalle, JSON_UNESCAPED_UNICODE), self::ahora(),
        ]);
    }
}
