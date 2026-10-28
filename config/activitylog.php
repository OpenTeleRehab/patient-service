<?php

use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Models\Activity;

return [

    /*
     * If set to false, no activities will be saved to the database.
     */
    'enabled' => env('ACTIVITY_LOGGER_ENABLED', true),

    /*
     * When the clean command is executed, all recorded activities older than
     * the number of days specified here will be deleted.
     */
    'clean_after_days' => env('ACTIVITY_LOGGER_AGE', 1),

    /*
     * If no log name is passed to the activity() helper
     * we use this default log name.
     */
    'default_log_name' => 'patient_service',

    /*
     * You can specify an auth driver here that gets user models.
     * If this is null we'll use the default Laravel auth driver.
     */
    'default_auth_driver' => null,

    /*
     * If set to true, the subject relationship on activities
     * will include soft deleted models.
     */
    'include_soft_deleted_subjects' => false,

    /*
     * This model will be used to log activity. It uses the `activity_log` table
     * on the default database connection.
     */
    'activity_model' => Activity::class,

    /*
     * These attributes will be excluded from logging for all models.
     */
    'default_except_attributes' => [],

    /*
     * When enabled, activities are buffered in memory and inserted in bulk
     * after the response has been sent.
     */
    'buffer' => [
        'enabled' => env('ACTIVITYLOG_BUFFER_ENABLED', false),
    ],

    /*
     * The action classes used to log and clean activities.
     */
    'actions' => [
        'log_activity' => LogActivityAction::class,
        'clean_log' => CleanActivityLogAction::class,
    ],
];
