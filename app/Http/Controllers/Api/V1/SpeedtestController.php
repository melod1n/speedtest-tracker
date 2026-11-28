<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ookla\RunSpeedtest as RunSpeedtestAction;
use App\Actions\OpenSpeedTest\RunOpenSpeedTest;
use App\Http\Resources\V1\ResultResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

class SpeedtestController extends ApiController
{
    /**
     * POST /api/v1/speedtests/run
     * Run a new speedtest. Ookla remains the default engine.
     */
    public function __invoke(Request $request)
    {
        if ($request->user()->tokenCant('speedtests:run')) {
            return $this->sendResponse(
                data: null,
                message: 'You do not have permission to run speedtests.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $validator = Validator::make($request->all(), [
            'server_id' => 'sometimes|integer',
            'engine' => 'sometimes|in:ookla,openspeedtest',
        ]);

        if ($validator->fails()) {
            return $this->sendResponse(
                data: $validator->errors(),
                message: 'Validation failed.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($request->input('engine', 'ookla') === 'openspeedtest') {
            try {
                $result = app(RunOpenSpeedTest::class)->handle(
                    scheduled: true,
                    dispatchedBy: $request->user()->id,
                );
            } catch (Throwable $e) {
                return $this->sendResponse(
                    data: null,
                    message: 'OpenSpeedTest failed: '.$e->getMessage(),
                    code: Response::HTTP_BAD_GATEWAY,
                );
            }

            return $this->sendResponse(
                data: new ResultResource($result),
                message: 'OpenSpeedTest completed.',
                code: Response::HTTP_CREATED,
            );
        }

        $result = RunSpeedtestAction::run(
            scheduled: true,
            serverId: $request->input('server_id'),
            dispatchedBy: $request->user()->id,
        );

        return $this->sendResponse(
            data: new ResultResource($result),
            message: 'Speedtest added to the queue.',
            code: Response::HTTP_CREATED,
        );
    }
}
