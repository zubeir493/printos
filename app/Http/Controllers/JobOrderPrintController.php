<?php

namespace App\Http\Controllers;

use App\Models\JobOrder;
use App\Services\JobOrderPrintPdf;
use App\Support\Permissions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class JobOrderPrintController extends Controller
{
    public function __invoke(JobOrder $jobOrder, JobOrderPrintPdf $printPdf): Response
    {
        Gate::authorize('view', $jobOrder);
        abort_unless(Permissions::allows('job-orders', 'print_job_order'), 403);

        return $printPdf->download($jobOrder);
    }
}
