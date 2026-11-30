<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Http\Responses\FailedPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Forgot password" must not say whether an address has an account (EA audit S-04). An unknown address gets exactly
 * the reply a known one gets; other failures (the broker's one-link-a-minute throttle) keep Fortify's message.
 */
class GenericPasswordResetLinkResponse extends FailedPasswordResetLinkRequestResponse
{
    public function toResponse($request): Response
    {
        if ($this->status !== Password::INVALID_USER) {
            return parent::toResponse($request);
        }

        $message = trans(Password::RESET_LINK_SENT);

        return $request->wantsJson()
            ? new JsonResponse(['message' => $message], 200)
            : back()->with('status', $message);
    }
}
