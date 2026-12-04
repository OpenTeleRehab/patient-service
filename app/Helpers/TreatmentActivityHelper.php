<?php

namespace App\Helpers;

use App\Http\Resources\QuestionnaireAnswerResource;
use App\Models\Activity;
use App\Models\Forwarder;
use App\Models\Goal;
use App\Models\QuestionnaireAnswer;
use App\Models\TreatmentPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

class TreatmentActivityHelper
{
    /**
     * @param \App\Models\TreatmentPlan $treatmentPlan
     * @param \Illuminate\Http\Request $request
     * @param false $includedGoals
     * @param bool $isExport An export is a record of the plan, so nothing may be left out of it unnoticed: it fails when
     *                       the library can't be read, and keeps activities whose library item was deleted.
     *
     * @return array
     * @throws \Illuminate\Http\Client\RequestException
     */
    public static function getActivities(TreatmentPlan $treatmentPlan, Request $request, $includedGoals = false, $isExport = false)
    {
        $result = [];
        $activities = $treatmentPlan->activities->sortBy(function ($activity) {
            return [$activity->week, $activity->day];
        });

        $exercises = [];
        $materials = [];
        $questionnaires = [];

        $exerciseIds = $activities
            ->where('type', Activity::ACTIVITY_TYPE_EXERCISE)
            ->pluck('activity_id')
            ->unique();
        $materialIds = $activities
            ->where('type', Activity::ACTIVITY_TYPE_MATERIAL)
            ->pluck('activity_id')
            ->unique();
        $questionnaireIds = $activities
            ->where('type', Activity::ACTIVITY_TYPE_QUESTIONNAIRE)
            ->pluck('activity_id')
            ->unique();

        $access_token = Forwarder::getAccessToken(Forwarder::ADMIN_SERVICE);
        if ($exerciseIds->count()) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/exercise/list/by-ids', [
                'exercise_ids' => $exerciseIds->toArray(),
                'lang' => $request->input('lang')
            ])->throwIf($isExport);

            if (!empty($response) && $response->successful()) {
                $exercises = $response->json()['data'];
            }
        }

        if ($materialIds->count()) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/education-material/list/by-ids', [
                'material_ids' => $materialIds->toArray(),
                'lang' => $request->input('lang')
            ])->throwIf($isExport);

            if (!empty($response) && $response->successful()) {
                $materials = $response->json()['data'];
            }
        }

        if ($questionnaireIds->count()) {
            $response = Http::withToken($access_token)->get(env('ADMIN_SERVICE_URL') . '/questionnaire/list/by-ids', [
                'questionnaire_ids' => $questionnaireIds->toArray(),
                'lang' => $request->input('lang')
            ])->throwIf($isExport);

            if (!empty($response) && $response->successful()) {
                $questionnaires = $response->json()['data'];
            }
        }

        $previousActivity = $activities ? $activities->first() : null;
        foreach ($activities as $key => $activity) {
            $date = $treatmentPlan->start_date->modify('+' . ($activity->week - 1) . ' week')
                ->modify('+' . ($activity->day - 1) . ' day')
                ->format(config('settings.defaultTimestampFormat'));

            // Reset for each row: a row matching nothing (a goal row had no branch) used to reuse the previous row's
            // filter, which array_shift had already emptied, so every rated goal was dropped from the plan.
            $activityObj = null;
            if ($activity->type === Activity::ACTIVITY_TYPE_EXERCISE) {
                $activityObj = Arr::first($exercises, fn($n) => $n['id'] == $activity->activity_id);
            } elseif ($activity->type === Activity::ACTIVITY_TYPE_MATERIAL) {
                $activityObj = Arr::first($materials, fn($n) => $n['id'] == $activity->activity_id);
            } elseif ($activity->type === Activity::ACTIVITY_TYPE_QUESTIONNAIRE) {
                $activityObj = Arr::first($questionnaires, fn($n) => $n['id'] == $activity->activity_id);
            } elseif ($activity->type === Activity::ACTIVITY_TYPE_GOAL && $activity->completed) {
                // A goal row is a patient's rating of that day or week, which the therapist's goal tracking graph needs
                // too; goals still to rate are only for the patient and are added by addGoals()
                $goal = $treatmentPlan->goals->firstWhere('id', $activity->activity_id);
                if ($goal) {
                    $activityObj = [
                        'title' => $goal->title,
                        'frequency' => $goal->frequency,
                        'treatment_plan_id' => $activity->treatment_plan_id,
                    ];
                }
            }

            if (empty($activityObj) && $isExport) {
                $activityObj = self::getDeletedItem($activity);
            }

            // A row with nothing to show (a library item gone, a goal row that isn't a rating) still counts for the
            // day's goals below: skipping it lost the last day's goals when it was the plan's last row.
            if (!empty($activityObj)) {
                $activityObj['id'] = $activity->id;

                // Custom Sets/Reps in Treatment.
                if ($activity->sets !== null) {
                    $activityObj['sets'] = $activity->sets;
                }
                if ($activity->reps !== null) {
                    $activityObj['reps'] = $activity->reps;
                }

                $result[] = array_merge([
                    'date' => $date,
                    'created_by' => $activity->created_by,
                    'activity_id' => $activity->activity_id,
                    'completed' => $activity->completed,
                    'pain_level' => $activity->pain_level,
                    'completed_sets' => $activity->completed_sets,
                    'completed_reps' => $activity->completed_reps,
                    'satisfaction' => $activity->satisfaction,
                    'type' => $activity->type,
                    'submitted_date' => $activity->submitted_date,
                    'answers' => QuestionnaireAnswerResource::collection($activity->answers),
                    'week' => $activity->week,
                    'day' => $activity->day,
                    'additional_information' => $activity->additional_information,
                    'score' => $activity->answers->sum('score'),
                ], $activityObj);
            }

            if ($includedGoals) {
                $dailyGoals = $treatmentPlan->goals->where('frequency', 'daily')->all();
                $weeklyGoals = $treatmentPlan->goals->where('frequency', 'weekly')->all();
            }

            // Add daily goals.
            if (!empty($dailyGoals)) {
                if ($previousActivity->day !== $activity->day || $previousActivity->week !== $activity->week) {
                    $previousDate = $treatmentPlan->start_date->modify('+' . ($previousActivity->week - 1) . ' week')
                        ->modify('+' . ($previousActivity->day - 1) . ' day')
                        ->format(config('settings.defaultTimestampFormat'));
                    self::addGoals($dailyGoals, $activities, $previousActivity, $previousDate, 'daily', $result);
                }

                if ($key === array_key_last($activities->toArray())) {
                    $previousDate = $treatmentPlan->start_date->modify('+' . ($activity->week - 1) . ' week')
                        ->modify('+' . ($activity->day - 1) . ' day')
                        ->format(config('settings.defaultTimestampFormat'));
                    self::addGoals($dailyGoals, $activities, $activity, $previousDate, 'daily', $result);
                }
            }

            // Add weekly goals.
            if (!empty($weeklyGoals)) {
                if ($previousActivity->week !== $activity->week) {
                    $previousDate = $treatmentPlan->start_date->modify('+' . ($previousActivity->week - 1) . ' week')
                        ->modify('+' . ($previousActivity->day - 1) . ' day')
                        ->format(config('settings.defaultTimestampFormat'));
                    self::addGoals($weeklyGoals, $activities, $previousActivity, $previousDate, 'weekly', $result);
                }

                if ($key === array_key_last($activities->toArray())) {
                    $previousDate = $treatmentPlan->start_date->modify('+' . ($activity->week - 1) . ' week')
                        ->modify('+' . ($activity->day - 1) . ' day')
                        ->format(config('settings.defaultTimestampFormat'));
                    self::addGoals($weeklyGoals, $activities, $activity, $previousDate, 'weekly', $result);
                }
            }
            $previousActivity = clone $activity;
        }

        // A day's goals are only added once the next day's first row is in, and a rating keeps its row's position even
        // when an activity is added to that day later, so put each day back in order with its goals last.
        usort($result, fn($a, $b) => [$a['week'], $a['day'], $a['type'] === Activity::ACTIVITY_TYPE_GOAL]
            <=> [$b['week'], $b['day'], $b['type'] === Activity::ACTIVITY_TYPE_GOAL]);

        return [
            'activities' => $result,
            'previewData' => [
                'exercises' => $exercises,
                'materials' => $materials,
                'questionnaires' => $questionnaires
            ]];
    }

    /**
     * Stands in for a library item that was deleted for good (e.g. a therapist's own, along with their account), so the
     * patient's results are still exported. It has no title: that's for the export to translate.
     *
     * @param \App\Models\Activity $activity
     *
     * @return array|null
     */
    private static function getDeletedItem(Activity $activity)
    {
        switch ($activity->type) {
            case Activity::ACTIVITY_TYPE_EXERCISE:
                return ['title' => null, 'files' => [], 'sets' => 0, 'reps' => 0, 'additional_fields' => []];
            case Activity::ACTIVITY_TYPE_MATERIAL:
                return ['title' => null, 'file' => null];
            case Activity::ACTIVITY_TYPE_QUESTIONNAIRE:
                return [
                    'title' => null,
                    'description' => '',
                    // Typed answers can still be shown. Chosen ones are only ids of options that went with the questionnaire.
                    'questions' => $activity->answers->map(fn ($answer) => [
                        'id' => $answer->question_id,
                        'title' => '',
                        'file' => null,
                        'type' => is_string(QuestionnaireAnswer::parseAnswer($answer->answer))
                            ? QuestionnaireAnswer::QUESTIONNAIRE_TYPE_OPEN_TEXT
                            : QuestionnaireAnswer::QUESTIONNAIRE_TYPE_CHECKBOX,
                        'answers' => [],
                    ])->all(),
                ];
            default:
                return null;
        }
    }

    /**
     * @param array $goals
     * @param array $activities
     * @param array $previousActivity
     * @param Date $previousDate
     * @param string  $frequency
     * @param array $result
     *
     * @return void
     */
    private static function addGoals($goals, $activities, $previousActivity, $previousDate, $frequency, &$result)
    {
        foreach ($goals as $goal) {
            // Only a rating counts: a goal row that isn't completed would otherwise hide that day's goal
            $completed = $activities->where('type', Activity::ACTIVITY_TYPE_GOAL)
                ->where('completed', true)
                ->where('activity_id', $goal->id)
                ->where('week', $previousActivity->week)
                // A weekly goal is rated once a week, whichever day that was: the week's last day moves when an
                // activity is added to a later day
                ->when($frequency === 'daily', fn ($ratings) => $ratings->where('day', $previousActivity->day))
                ->count();
            if (!$completed) {
                $result[] = [
                    'date' => $previousDate,
                    'activity_id' => $goal->id,
                    'title' => $goal->title,
                    'completed' => false,
                    'type' => Activity::ACTIVITY_TYPE_GOAL,
                    'frequency' => $frequency,
                    'week' => $previousActivity->week,
                    'day' => $previousActivity->day,
                    'treatment_plan_id' => $previousActivity->treatment_plan_id,
                ];
            }
        }
    }
}
