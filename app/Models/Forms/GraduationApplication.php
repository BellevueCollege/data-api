<?php

namespace App\Models\Forms;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;

class GraduationApplication
{
    //
    public static function createRecord(
        $sid,
        $email,
        $received,
        $quarter,
        $programCode,
        $concentration,
        $diplomaName,
        $reqYear,
        $entryID,
        $isUpdate
    ) {

        $tsql = 'EXEC [usp_InsertIntoGradApps]'
                    . '@grSID = :grSID,'
                    //. '@BCEmail = :BCEmail,' // Disabled as it is not needed at this time
                    . '@grReceived = :grReceived,'
                    . '@grQuarter = :grQuarter,'
                    . '@grProgramCode = :grProgramCode,'
                    . '@grConcentration = :grConcentration,'
                    . '@grDiplomaName = :grDiplomaName,'
                    . '@grReqYear = :grReqYear,'
                    . '@EntryID = :EntryID,'
                    . '@IsUpdate = :IsUpdate;';

        $input_data = array(
            'grSID'           => $sid,
            //'BCEmail'         => $email, // Disabled as it is not needed at this time
            'grReceived'      => $received,
            'grQuarter'       => $quarter,
            'grProgramCode'   => $programCode,
            'grConcentration' => $concentration,
            'grDiplomaName'   => $diplomaName,
            'grReqYear'       => $reqYear,
            'EntryID'         => $entryID,
            'IsUpdate'        => $isUpdate,
        );

        /**
         * Write to Database
         */
        try
        {
            $update = DB::connection('evalforms')->update($tsql, $input_data);
        }
        catch(\Exception $error)
        {
            // Driver messages include the bound student id, so they stay in the log.
            Log::error('Graduation application write failed', ['message' => $error->getMessage()]);

            return self::rejectedWriteResponse();
        }

    }

    /**
     * Response for any graduation application that could not be recorded.
     * It is the same for every cause so callers cannot learn why it failed.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public static function rejectedWriteResponse()
    {
        return response()->json(['message' => 'Unable to record form submission.'], 503);
    }
}
