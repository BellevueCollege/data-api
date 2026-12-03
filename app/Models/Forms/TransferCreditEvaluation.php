<?php

namespace App\Models\Forms;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;

class TransferCreditEvaluation
{
    //
    public static function createRecord(
        $sid,
        $received,
        $programCode,
        $military,
        $internationalTranscript,
        $entryID
    ) {

        $tsql = 'EXEC [usp_InsertIntoCreditReviews]'
                    . '@crSID = :crSID,'
                    . '@crReceived = :crReceived,'
                    . '@crProgramCode = :crProgramCode,'
                    . '@crMilitary = :crMilitary,'
                    . '@crInternationalTranscript = :crInternationalTranscript,'
                    . '@EntryID = :EntryID;';

        $input_data = array(
            'crSID'                     => $sid,
            'crReceived'                => $received,
            'crProgramCode'             => $programCode,
            'crMilitary'                => $military,
            'crInternationalTranscript' => $internationalTranscript,
            'EntryID'                   => $entryID,
        );

        /**
         * Write to Database
         */

        try {
            $update = DB::connection('evalforms')->update($tsql, $input_data);
        } catch (\Exception $error) {
            // Driver messages include the bound student id, so they stay in the log.
            Log::error('Transfer credit evaluation write failed', ['message' => $error->getMessage()]);

            return self::rejectedWriteResponse();
        }
    }

    /**
     * Response for any transfer credit evaluation that could not be recorded.
     * It is the same for every cause so callers cannot learn why it failed.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public static function rejectedWriteResponse()
    {
        return response()->json(['message' => 'Unable to record form submission.'], 503);
    }
}
