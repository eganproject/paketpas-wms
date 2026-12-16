<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jadwal satu karyawan pada satu tanggal; menimpa pola shift dan jam kerja.
 * work_shift_id kosong = libur.
 */
class WorkSchedule extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['employee_id', 'date', 'work_shift_id', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /**
     * Isi atau ganti jadwal satu tanggal. Dicari dengan whereDate karena
     * SQLite menyimpan kolom date sebagai teks berjam.
     */
    public static function put(int $employeeId, string $date, ?int $shiftId, ?string $note = null, ?int $userId = null): self
    {
        $row = static::query()->where('employee_id', $employeeId)->whereDate('date', $date)->first()
            ?? new static(['employee_id' => $employeeId, 'date' => $date]);

        $row->fill(['work_shift_id' => $shiftId, 'note' => $note]);
        $row->created_by ??= $userId;
        $row->save();

        return $row;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }
}
