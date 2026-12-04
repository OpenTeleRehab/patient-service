<?php

namespace App\Models;

use App\Enums\ExportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A patient's "Download my data", built by GeneratePatientDataExport.
 */
class PatientDataExport extends Model
{
    use HasUuids;

    /**
     * In storage/app
     */
    const FOLDER = 'patient-data-exports';

    /**
     * The zips hold medical data, so they aren't kept longer than it takes to download them.
     */
    const KEPT_FOR_HOURS = 24;

    /**
     * An export still in progress after this, waiting for a worker included, isn't coming anymore.
     */
    const STALE_AFTER_MINUTES = 30;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'user_id',
        'status',
        'timezone',
        'downloaded_at',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'status' => ExportStatus::class,
        'downloaded_at' => 'datetime',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Those to continue with rather than start another: in progress, or ready and not downloaded yet. One that was
     * downloaded isn't, as the patient would get old data.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return void
     */
    public function scopeReusable(Builder $query)
    {
        $query->where(function (Builder $query) {
            $query->where(function (Builder $query) {
                $query->where('status', ExportStatus::IN_PROGRESS)
                    ->where('created_at', '>', now()->subMinutes(self::STALE_AFTER_MINUTES));
            })->orWhere(function (Builder $query) {
                $query->where('status', ExportStatus::SUCCESS)
                    ->whereNull('downloaded_at')
                    ->where('created_at', '>', now()->subHours(self::KEPT_FOR_HOURS));
            });
        });
    }

    /**
     * @return string
     */
    public function path()
    {
        return Storage::path($this->file());
    }

    /**
     * @return bool
     */
    public function isReady()
    {
        return $this->status === ExportStatus::SUCCESS && Storage::exists($this->file());
    }

    /**
     * @return void
     */
    public function deleteFile()
    {
        Storage::delete($this->file());
    }

    /**
     * @return string
     */
    private function file()
    {
        return self::FOLDER . '/' . $this->id . '.zip';
    }
}
