@mod @mod_vimipad @core_completion @javascript
Feature: Completion rules of ViMi Pad in the forms for a whole course
  In order to set up many activities at once
  As a teacher
  I need the rules of ViMi Pad in the default and in the bulk completion form

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category | enablecompletion | numsections |
      | Course 1 | C1        | 0        | 1                | 1           |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Tay       | Teacher  | teacher1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity | name      | course | idnumber | completion |
      | vimipad  | First one | C1     | one      | 0          |
      | vimipad  | Other one | C1     | two      | 0          |
    And I am on the "Course 1" course page logged in as teacher1
    And I navigate to "Course completion" in current page administration

  Scenario: Defaults are used for the next activity
    Given I set the field "Course completion tertiary navigation" to "Default activity completion"
    And I click on "Expand ViMi Pad" "button"
    When I set the following fields to these values:
      | id_completion_vimipad_2 | 1 |
      | completionminnodesenabled_vimipad | 1 |
      | completionminnodes_vimipad | 4 |
    And I click on "Save changes" "button" in the "[data-region='activitycompletion-vimipad']" "css_element"
    Then I should see "Changes saved"
    And I add a "vimipad" activity to course "Course 1" section "1"
    And I expand all fieldsets
    And the field "Add requirements" matches value "1"
    And the field "completionminnodesenabled" matches value "1"
    And the field "completionminnodes" matches value "4"

  Scenario: One form for several activities
    Given I set the field "Course completion tertiary navigation" to "Bulk edit activity completion"
    And I click on "First one" "checkbox"
    And I click on "Other one" "checkbox"
    And I click on "Edit" "button"
    When I set the following fields to these values:
      | Add requirements | 1 |
      | completionminnodesenabled | 1 |
      | completionminnodes | 3 |
    And I click on "Save changes" "button"
    Then I should see "Changes saved"
    And I am on the "Other one" "vimipad activity editing" page
    And I expand all fieldsets
    And the field "completionminnodesenabled" matches value "1"
    And the field "completionminnodes" matches value "3"
