<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuestionnaireAnswer extends Model
{
    use HasFactory;

    const QUESTIONNAIRE_TYPE_CHECKBOX = 'checkbox';
    const QUESTIONNAIRE_TYPE_MULTIPLE = 'multiple';
    const QUESTIONNAIRE_TYPE_OPEN_NUMBER = 'open-number';
    const QUESTIONNAIRE_TYPE_OPEN_TEXT = 'open-text';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'activity_id',
        'question_id',
        'answer',
        'score',
    ];

    /**
     * Indicates if the model should be timestamped.
     *
     * @var boolean
     */
    public $timestamps = false;

    /**
     * The patient's answer: typed text, the id of the chosen option, or an array of ids for a checkbox question.
     * Answers are saved serialized, but production also has some that aren't (a plain "3"). Those are returned as they
     * are, so an option's id can be a string: compare it loosely.
     *
     * @param string|null $answer The answer column.
     *
     * @return mixed
     */
    public static function parseAnswer($answer)
    {
        $value = @unserialize((string) $answer, ['allowed_classes' => false]);

        return $value === false && $answer !== serialize(false) ? $answer : $value;
    }
}
