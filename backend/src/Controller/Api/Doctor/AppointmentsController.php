<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

/**
 * Doctor-specific route adapter for the shared appointment actions.
 *
 * The doctor prefix resolves this controller namespace, while the
 * implementation remains shared with the patient appointment controller.
 */
class AppointmentsController extends \App\Controller\Api\AppointmentsController
{
}
