<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

/** Public failure boundary: codes only, never submitted editorial/contact data. */
final class CalendarException extends \RuntimeException
{
    public function __construct(private readonly string $codeName = 'calendar.storage', private readonly array $errors = [])
    {
        parent::__construct($codeName);
    }
    public function errorCode(): string { return $this->codeName; }
    public function fieldErrors(): array { return $this->errors; }
}
