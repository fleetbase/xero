<?php

namespace Fleetbase\Xero\Http\Controllers;

use Fleetbase\Xero\Auth\AppCredentials;
use Fleetbase\Xero\Auth\XeroOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * What the instance administrator's Xero screen needs beyond Ledger's own app-credentials
 * endpoint (which stores and returns the client id and secret): the redirect URI to paste
 * into the Xero app, and a way to check that Xero accepts what was entered.
 *
 * Nothing here returns a secret.
 */
class XeroAppController extends Controller
{
    public function show(AppCredentials $credentials): JsonResponse
    {
        $redirectUri = $credentials->redirectUri();

        return new JsonResponse([
            'redirect_uri' => $redirectUri,
            // Xero refuses anything but https (and http://localhost), so say so up front.
            'redirect_uri_allowed' => $credentials->redirectUriIsAllowed($redirectUri),
            'configured'           => $credentials->configured(),
            'source'               => $credentials->source(),
        ]);
    }

    public function test(XeroOAuth $oauth): JsonResponse
    {
        return new JsonResponse($oauth->checkAppCredentials());
    }
}
