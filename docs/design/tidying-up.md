Tidying up
==========

"Tidy up" has two modes, each for the whole map or for what is selected:

| Mode | What it does |
|---|---|
| Gently | Leaves everything where it is and moves only what is in the way of something else. |
| Arrange anew | Works out the arrangement from the structure of the map, as the diagram form has declared it. |

The code is in `js/src/graph/tidy/`: `tidy.ts` (the whole of it), `structures.ts` (the arrangements), `space.ts` (rectangles
and free places), `lines.ts` (routes and labels).

What always holds
-----------------

* A node stays in its containers and out of the others. Containers that overlap on purpose stay together.
* What has not been selected, what is locked and what somebody else is editing does not move, but is in the way.
* The order that carries meaning in a form is kept, such as that of a timeline.
* A relation goes around elements that it does not belong to. Every label gets a free place.
* If that cannot be had, nothing changes, and the message names the elements that do not go together.
* Tidying up a map that has just been tidied up changes nothing.
* It is one step: for undoing, for the others, in the history, and in the figures about contributions.

What a form declares
--------------------

`get_tidy_rules()` of the subplugin returns an array:

| Key | Meaning |
|---|---|
| `structure` | `layers` (levels in a direction), `radial` (branches around a centre), `spine` (a backbone with bones), `line` (one after the other), `rows` (groups and loose notes) or `network` (relations of about equal length) |
| `direction` | where levels, a line or a backbone lead, with `x` to the right and `y` downwards |
| `types` | the relation types that make the structure, or none for all of them |
| `arrows` | whether the arrow of a relation says where it leads |
| `overlap` | whether containers may overlap on purpose, as sets do |

Nothing in the editor knows a form by its name. A form without rules is not tidied up, and the button says why.

A route is stored with the layout, together with the two places it connects. As soon as one of the two nodes is moved,
the route is of no effect any more and the line is drawn as its form draws it.
