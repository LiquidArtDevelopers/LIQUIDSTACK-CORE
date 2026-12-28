<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use Closure;
use PDO;

/**
 * Límite compartido por animal, independiente de la sesión y del dispositivo.
 * Classroom confirma la transacción de un fallo antes de responder con el error de acceso.
 */
final class PupilAttempts
{
    private readonly Closure $clock;

    public function __construct(private readonly PDO $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    public function install(): void
    {
        $this->installHistory();
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS pupil_attempts (
                id TEXT PRIMARY KEY NOT NULL REFERENCES profiles(id) ON DELETE CASCADE CHECK(id <> 'teacher'),
                failures INTEGER NOT NULL CHECK(failures BETWEEN 1 AND 5),
                locked_until INTEGER NOT NULL
            )
            SQL);
    }

    public function installHistory(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS pupil_failures (
            sequence INTEGER PRIMARY KEY, animal TEXT NOT NULL, happened INTEGER NOT NULL, wait_seconds INTEGER NOT NULL
        )');
    }

    public function history(): array
    {
        $this->db->prepare('DELETE FROM pupil_failures WHERE happened < ?')->execute([($this->clock)() - 604800]);
        return $this->db->query('SELECT animal, happened, wait_seconds FROM pupil_failures ORDER BY sequence DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Segundos restantes. Consultar antes de comprobar el PIN. */
    public function retryAfter(string $id): int
    {
        $stmt = $this->db->prepare('SELECT locked_until FROM pupil_attempts WHERE id=?');
        $stmt->execute([$id]);
        return max(0, (int) $stmt->fetchColumn() - ($this->clock)());
    }

    /** Un fallo durante el bloqueo no cuenta ni retrasa su fin. Devuelve segundos de espera. */
    public function fail(string $id): int
    {
        // SQLite evalúa ambas asignaciones con el contador ANTERIOR al intento.
        // El tercer y cuarto fallo esperan un minuto, el quinto quince. Después empieza otro ciclo.
        $stmt = $this->db->prepare(<<<'SQL'
            INSERT INTO pupil_attempts (id, failures, locked_until)
            SELECT id, 1, 0 FROM profiles WHERE id=:id AND id <> 'teacher' AND enabled=1
            ON CONFLICT(id) DO UPDATE SET
                failures = CASE WHEN failures=5 THEN 1 ELSE failures+1 END,
                locked_until = CASE
                    WHEN failures IN (2, 3) THEN :now + 60
                    WHEN failures=4 THEN :now + 900
                    ELSE 0
                END
            WHERE locked_until <= :now
            SQL);
        $stmt->bindValue(':id', $id);
        $stmt->bindValue(':now', ($this->clock)(), PDO::PARAM_INT);
        $stmt->execute();
        $wait = $this->retryAfter($id);
        if ($stmt->rowCount()) {
            $this->db->prepare('INSERT INTO pupil_failures (animal,happened,wait_seconds) VALUES (?,?,?)')
                ->execute([$id, ($this->clock)(), $wait]);
            $this->db->exec('DELETE FROM pupil_failures WHERE sequence <= (SELECT MAX(sequence)-100 FROM pupil_failures)');
        }
        return $wait;
    }

    /** Tras un acceso correcto, cambio de PIN o desbloqueo docente. */
    public function reset(string $id): void
    {
        $this->db->prepare('DELETE FROM pupil_attempts WHERE id=?')->execute([$id]);
    }

    /** @return array<string,int> Solo para el docente, segundos pendientes por animal activo. */
    public function locks(): array
    {
        $stmt = $this->db->prepare(<<<'SQL'
            SELECT id, locked_until - :now
            FROM pupil_attempts JOIN profiles USING(id)
            WHERE enabled=1 AND locked_until > :now
            ORDER BY id
            SQL);
        $stmt->bindValue(':now', ($this->clock)(), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
