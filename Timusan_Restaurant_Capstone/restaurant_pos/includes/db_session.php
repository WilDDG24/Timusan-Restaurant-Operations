<?php

class DbSessionHandler implements SessionHandlerInterface
{
  private PDO $pdo;

  public function __construct(PDO $pdo)
  {
    $this->pdo = $pdo;
  }

  public function open($path, $name): bool
  {
    $this->pdo->exec(
      "CREATE TABLE IF NOT EXISTS php_sessions (
        id VARCHAR(128) PRIMARY KEY,
        data MEDIUMTEXT NOT NULL,
        updated_at INT UNSIGNED NOT NULL
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    return true;
  }

  public function close(): bool
  {
    return true;
  }

  public function read($id): string|false
  {
    $stmt = $this->pdo->prepare('SELECT data FROM php_sessions WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetchColumn();
    return $row === false ? '' : (string)$row;
  }

  public function write($id, $data): bool
  {
    $stmt = $this->pdo->prepare(
      'INSERT INTO php_sessions (id, data, updated_at) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)'
    );
    return $stmt->execute([$id, $data, time()]);
  }

  public function destroy($id): bool
  {
    $stmt = $this->pdo->prepare('DELETE FROM php_sessions WHERE id = ?');
    return $stmt->execute([$id]);
  }

  public function gc($max_lifetime): int|false
  {
    $cutoff = time() - (int)$max_lifetime;
    $stmt = $this->pdo->prepare('DELETE FROM php_sessions WHERE updated_at < ?');
    $stmt->execute([$cutoff]);
    return $stmt->rowCount();
  }
}
