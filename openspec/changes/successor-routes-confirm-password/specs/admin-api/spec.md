## MODIFIED Requirements

### Requirement: Every page action is an OCS API route

#### Scenario: Adding a successor confirms the password

@e2e exclude covered by tests/unit/Controller/LifecycleControllerTest.php::testAddingASuccessorAsksForThePasswordAndAnswersOnBothPaths (phpunit): the attribute is read from the route by reflection, and the admin page's own password prompt is the one every other write uses

- **GIVEN** an administrator who has not confirmed their password recently
- **WHEN** they call `POST /api/successors`
- **THEN** the request is refused until the password is confirmed, and the successor list is unchanged

#### Scenario: Removing a successor confirms the password

@e2e exclude covered by tests/unit/Controller/LifecycleControllerTest.php::testRemovingASuccessorAsksForThePasswordAndAnswersOnBothPaths (phpunit): the attribute is read from the route by reflection, and the admin page's own password prompt is the one every other write uses

- **GIVEN** an administrator who has not confirmed their password recently
- **WHEN** they call `DELETE /api/successors/{from}/{to}`
- **THEN** the request is refused until the password is confirmed, and the entry stays
