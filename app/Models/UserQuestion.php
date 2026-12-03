<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;

class UserQuestion
{
    /**
     * Write User Question to Database. Return any errors.
     */
    public static function createUserQuestionRecord(/*$createDT,*/
                                            $question)
    {
        $tsql = 'EXEC [usp_InsertUserQuestions]'
//                    . '@CreateDT = :CreateDT,'
                    . '@Question = :Question;';

        $input_data = array(
//            'CreateDT'     => $createDT,
            'Question' => $question,
        );

        /**
         * Write to Database
         */
        try
        {
            $update = DB::connection('copilot')->update($tsql, $input_data);
        }
        catch(\Exception $error)
        {
            // Driver messages expose SQL and bound values, so they stay in the log.
            Log::error('User question write failed', ['message' => $error->getMessage()]);

            return response()->json([
                'message' => 'Database Error: Unable to record submission.'], 503);
        }
        return response()->json([
            'message' => 'Transaction successfully written to database.'], 200);

    }
}
