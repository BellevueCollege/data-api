<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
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
            // The exception text names the database server and the SQL, so it is logged, not returned.
            report($error);
            return response()->json([
                'message' => 'Database Error: User question could not be written to database.'], 503);
        }
        return response()->json([
            'message' => 'Transaction successfully written to database.'], 200);

    }
}
