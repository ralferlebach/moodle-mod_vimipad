@mod @mod_vimipad
Feature: ViMi Pad honours Moodle group modes
  In order to run maps per group
  As a teacher
  I need the activity to show the group selector and to validate group settings

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email             |
      | student1 | Sam       | Student  | student1@test.com |
      | student2 | Sky       | Second   | student2@test.com |
      | teacher1 | Tay       | Teacher  | teacher1@test.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | teacher1 | C1     | editingteacher |
    And the following "groups" exist:
      | name    | course | idnumber |
      | Group A | C1     | GA       |
      | Group B | C1     | GB       |
    And the following "group members" exist:
      | user     | group |
      | student1 | GA    |
      | student2 | GB    |

  Scenario: A teacher sees the group selector under separate groups
    Given the following "activities" exist:
      | activity | name       | course | idnumber | defaultprofile | collaborationmode | groupmode |
      | vimipad  | Team map   | C1     | vimipad1 | conceptmap     | 1                 | 1         |
    When I am on the "Team map" "vimipad activity" page logged in as teacher1
    Then I should see "Group A"

  Scenario: With no groups there is no group selector for a student
    Given the following "activities" exist:
      | activity | name       | course | idnumber | defaultprofile | groupmode |
      | vimipad  | Solo map   | C1     | vimipad2 | conceptmap     | 0         |
    When I am on the "Solo map" "vimipad activity" page logged in as student1
    Then I should not see "Separate groups"

  Scenario: A group map requires a Moodle group mode
    When I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    And I add a "vimipad" activity to course "Course 1" section "1" and I fill the form with:
      | Activity name    | Group knowledge map |
      | Working mode     | Group work          |
      | Group mode       | No groups           |
    Then I should see "A group map requires a group mode"

  Scenario: The map of a group outside the grouping is closed
    Given the following "groupings" exist:
      | name       | course | idnumber |
      | Workshop   | C1     | GG       |
    And the following "grouping groups" exist:
      | grouping | group |
      | GG       | GA    |
    And the following "activities" exist:
      | activity | name       | course | idnumber | defaultprofile | collaborationmode | groupmode | grouping |
      | vimipad  | Team map   | C1     | vimipad1 | conceptmap     | 1                 | 2         | GG       |
    When I am on the "Team map" "vimipad activity" page logged in as student2
    Then I should not see "Group B"
    And I should not see "You are not a member of any group in this activity"
    When I am on the "Team map" "vimipad activity" page logged in as student1
    Then I should not see "You are not a member of any group in this activity"

  Scenario: Somebody without a participating group is told so
    Given the following "groupings" exist:
      | name       | course | idnumber |
      | Workshop   | C1     | GG       |
    And the following "grouping groups" exist:
      | grouping | group |
      | GG       | GA    |
    And the following "activities" exist:
      | activity | name       | course | idnumber | defaultprofile | collaborationmode | groupmode | grouping |
      | vimipad  | Team map   | C1     | vimipad1 | conceptmap     | 1                 | 1         | GG       |
    When I am on the "Team map" "vimipad activity" page logged in as student2
    Then I should see "You are not a member of any group in this activity"

  Scenario: Members of a group agree to the map that they have seen
    Given the following "users" exist:
      | username | firstname | lastname | email             |
      | student3 | Sol       | Third    | student3@test.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student3 | C1     | student |
    And the following "group members" exist:
      | user     | group |
      | student3 | GA    |
    And the following "activities" exist:
      | activity | name     | course | idnumber | defaultprofile | collaborationmode | groupmode | requireallteamsubmit |
      | vimipad  | Team map | C1     | vimipad1 | conceptmap     | 1                 | 1         | 1                    |
    And I am on the "Team map" "vimipad activity" page logged in as student1
    And I follow "Journal"
    And I press "Start submission process"
    And I should see "You have confirmed"
    And I am on the "Team map" "vimipad activity" page logged in as student3
    And I follow "Journal"
    # Somebody changes the map while this page is open.
    And the following "mod_vimipad > group edits" exist:
      | vimipad  | user     | group | label |
      | vimipad1 | student1 | GA    | Water |
    When I set the field "I agree to submit the ViMi." to "1"
    And I press "Submit for grading"
    Then I should see "No submission process is under way"
    And I should not see "Submitted for grading. The map is now locked."
    # Now it is the map as it is.
    When I press "Start submission process"
    And I should see "You have confirmed"
    And I am on the "Team map" "vimipad activity" page logged in as student1
    And I follow "Journal"
    And I set the field "I agree to submit the ViMi." to "1"
    And I press "Submit for grading"
    Then I should see "Submitted for grading. The map is now locked."
    And I should not see "Start submission process"

  Scenario: The page of the submission process shows the map that is agreed to
    Given the following "users" exist:
      | username | firstname | lastname | email             |
      | student3 | Sol       | Third    | student3@test.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student3 | C1     | student |
    And the following "group members" exist:
      | user     | group |
      | student3 | GA    |
    And the following "activities" exist:
      | activity | name     | course | idnumber | defaultprofile | collaborationmode | groupmode | requireallteamsubmit |
      | vimipad  | Team map | C1     | vimipad1 | conceptmap     | 1                 | 1         | 1                    |
    And the following "mod_vimipad > group edits" exist:
      | vimipad  | user     | group | label |
      | vimipad1 | student1 | GA    | Water |
    # The learner looks at the map with "Water" in it.
    And I am on the "Team map" "vimipad activity" page logged in as student3
    # Somebody else goes on working on it before the learner opens the submission process.
    And the following "mod_vimipad > group edits" exist:
      | vimipad  | user     | group | label   |
      | vimipad1 | student1 | GA    | Glacier |
    When I follow "Journal"
    Then I should see "The map to be submitted"
    And I should see "You agree to exactly this version."
    And I should see "Water"
    And I should see "Glacier"
    # What was shown can be agreed to, on purpose.
    When I press "Start submission process"
    And I should see "You have confirmed"
    And I am on the "Team map" "vimipad activity" page logged in as student1
    And I follow "Journal"
    And I should see "Glacier"
    And I set the field "I agree to submit the ViMi." to "1"
    And I press "Submit for grading"
    Then I should see "Submitted for grading. The map is now locked."
