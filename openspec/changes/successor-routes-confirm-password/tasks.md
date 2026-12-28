## 1. Build

- [x] 1.1 Add `#[PasswordConfirmationRequired(strict: false)]` to `addSuccessor` and `removeSuccessor`.
- [x] 1.2 Check that the admin page sends both calls through `ocsWrite`, which asks for the password (it does; no change).
- [x] 1.3 Add a unit test for each route that reads the attribute and the two paths.
