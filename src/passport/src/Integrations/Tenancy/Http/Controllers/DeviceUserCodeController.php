<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Http\Controllers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Passport\Bridge\DeviceCodeRepository;
use Hypervel\Passport\Contracts\DeviceUserCodeViewResponse;
use Hypervel\Routing\Redirector;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;

use function is_string;

class DeviceUserCodeController
{
    /**
     * Create the shared device-code entry point.
     */
    public function __construct(
        protected DeviceCodeRepository $codes,
        protected TenantRepository $tenants,
        protected Redirector $redirector,
        protected TenantUrlGenerator $tenantUrls,
        protected DomainRoleRegistry $roles,
    ) {
    }

    /**
     * Direct a live code to its existing owner's approval flow.
     */
    public function __invoke(Request $request, DeviceUserCodeViewResponse $viewResponse, string $role): RedirectResponse|DeviceUserCodeViewResponse
    {
        if ($this->roles->get($role)->resolver !== 'path') {
            throw MisconfigurationException::because(
                "The shared device entry requires a path-resolved browser role [{$role}]. Keep tenant browser interactions on the shared login host.",
            );
        }

        $userCode = $request->query('user_code');

        if ($userCode === null || $userCode === '') {
            return $viewResponse->withParameters(['request' => $request]);
        }

        $code = is_string($userCode) ? $this->codes->findByUserCode($userCode) : null;
        $tenant = $code === null ? null : $this->tenants->findByKey($code->getAttribute('tenant_id'));

        if ($tenant === null || ! $tenant->isActive() || $tenant->isLandlord()) {
            $request->session()->flashInput(['user_code' => is_string($userCode) ? $userCode : '']);

            return $this->redirector->route('passport.device')
                ->withErrors(['user_code' => 'Incorrect code.']);
        }

        $name = 'passport.device.authorizations.authorize';

        return $this->redirector->route($name, $this->tenantUrls->routeParameters($tenant, $name, [
            'user_code' => $code->user_code,
        ]), 303);
    }
}
