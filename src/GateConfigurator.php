<?php

declare(strict_types=1);

namespace Happenv\LaravelAccessControl;

use Happenv\LaravelAccessControl\Contracts\AuthControllable;
use Happenv\LaravelAccessControl\Contracts\PermissionDefinition;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate as FacadesGate;

final readonly class GateConfigurator
{
    public function __construct(
        private PermissionRegistry $permissionRegistry,
        private VoterRegistry $voterRegistry,
        private PermissionRestrictions $restrictions,
        private PermissionConditions $conditions,
    ) {}

    public function configure(): void
    {
        foreach ($this->permissionRegistry->permissions as $permission) {
            FacadesGate::define(
                $permission,
                function (
                    ?Authenticatable $user = null,
                    ...$arguments
                ) use (
                    $permission
                ): Response {
                    if (! $user instanceof Authenticatable) {
                        return Response::deny('Unauthenticated.');
                    }

                    // Before the principal's own check, and for EVERY principal: an application
                    // may answer `hasPermissionTo()` itself (an administrator short-circuit) and
                    // never reach the traits. Asked on every call -- this closure outlives the request.
                    if ($this->restrictions->isRestricted($permission)) {
                        return Response::deny($this->refusal($permission));
                    }

                    // FAILS CLOSED: an account that cannot be asked holds nothing. Letting it through
                    // would grant every permission to a second kind of account in the application, or
                    // to a model that uses the traits and forgets the interface.
                    if (! $user instanceof AuthControllable || ! $user->hasPermissionTo($permission)) {
                        return Response::deny($this->refusal($permission));
                    }

                    // Last, and for every account — also one answering hasPermissionTo() itself, which
                    // never reaches the traits. The same refusal as a missing grant: to the caller it
                    // is the same problem.
                    if (! $this->conditions->metBy($permission, $user)) {
                        return Response::deny($this->refusal($permission));
                    }

                    return $this->voterRegistry->vote(
                        $permission,
                        $user,
                        ...$arguments
                    );
                }
            );
        }
    }

    /**
     * The words a refusal comes back in — for a missing grant, a restricted one and an unmet condition alike.
     *
     * ONE refusal for both, deliberately. Consumers publish it verbatim and match on it (an API
     * error envelope, a client that tells "ask for the grant" apart from "sign in"), and on the
     * caller's side the two are the same problem: this principal cannot do this now. A third
     * message would be a new string for every consumer to learn, and would announce the
     * application's internal condition to whoever made the call. The application explains its
     * restriction on its own surfaces.
     *
     * READ AT REFUSAL TIME, never at configure time. `configure()` runs once per worker under a
     * long-running server, so a value captured here would freeze whatever the booting process saw
     * and serve it for the life of the worker.
     *
     * The permission's VALUE, not its label: the value is what is granted, what sits in the
     * column and what a schema names in `ability:`. A label is translated, so it would put the
     * booting worker's locale into a message that may cross an organisation boundary.
     */
    private function refusal(PermissionDefinition $permission): string
    {
        return config('access-control.display_permission_in_exception') === true
            ? 'Unauthorized for ' . $permission->value
            : 'Unauthorized.';
    }
}
