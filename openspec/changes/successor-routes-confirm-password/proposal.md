# Proposal: adding or removing a successor confirms the password

## Why

The admin API spec says every route that changes state requires password confirmation. `POST /api/successors` and `DELETE /api/successors/{from}/{to}` change the stored successor list and did not ask for it, so a session that had not confirmed its password recently could still rewrite which app replaces which.

## What changes

`LifecycleController::addSuccessor` and `removeSuccessor` carry `#[PasswordConfirmationRequired(strict: false)]`, the same attribute as the other admin writes. The admin page already sends both calls through `ocsWrite`, which asks for the password first, so the page needs no change.
