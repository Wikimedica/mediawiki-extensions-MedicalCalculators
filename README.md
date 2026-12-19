# MedicalCalculators

Interactive clinical tools for MediaWiki: calculators, scores, scales and
decision rules, described by a versioned JSON schema, rendered in articles
and computed in the reader's browser.

## Writing a calculator

Authors fill in the parameters of one generic wrapper template; there is no
template per calculator. The wrapper template only contains:

```wikitext
<includeonly>{{#medicalcalculator:}}</includeonly>
```

Called without arguments, `{{#medicalcalculator:}}` reads every parameter its
enclosing template was called with:

```wikitext
{{Calculateur médical
| id = qtc-bazett
| title_fr = QT corrigé (formule de Bazett)
| input1_name = qt
| input1_label_fr = Intervalle QT
| input1_unit = ms
| input1_min = 100
| input1_max = 1000
| input2_name = hr
| input2_label_fr = Fréquence cardiaque
| input2_unit = /min
| input3_name = female
| input3_type = boolean
| input3_label_fr = Sexe féminin
| output1_name = qtc
| output1_label_fr = QT corrigé
| output1_formula = qt / sqrt(60 / hr)
| output1_unit = ms
| output1_decimals = 0
| output1_range1_max = 390
| output1_range1_label_fr = QT court
| output1_range2_below = if(female, 460, 450)
| output1_range2_label_fr = Normal
| output1_range3_label_fr = QT prolongé
| test1 = qt=400; hr=75 => qtc=447
}}
```

The full list of parameters is in the header of
`includes/Definition/ParameterMapper.php`. Parameter names are in English;
the wrapper template's TemplateData gives them localised labels. Text
parameters always end with the code of their language (`title_fr`,
`input1_label_fr`): the wiki's content language is required, and other
languages (`title_en`, `input1_label_en`) are translations; only the content
language is displayed for now.

`references_fr` holds the sources of the whole calculator as `<ref>` tags
(named references included): their footnote markers are shown next to the
title and the citations join the reference list of the page, also when the
calculator is transcluded elsewhere. A `<ref>` may be used in any other text
too.

`notes_fr` and `method_fr` are shown under the results, in two tabs:
"Notes" (population, limits, elements of interpretation) and "Méthode", an
optional statement of the formula or of the logic, for the reader who wants
to know how the result is obtained. Without `method_fr` the notes are shown
alone, without tabs. Without JavaScript, and in print, both are shown one
after the other.

`inputN_heading_fr` puts a heading above an input and starts a group: the
inputs that follow belong to it, up to the next input with a heading. Use it
to break a long list of criteria into parts.

A definition can also be written directly as JSON, for tools flat parameters
cannot express:

```wikitext
<medicalcalculator>{ "schema": 1, "id": "…", … }</medicalcalculator>
```

Both forms produce the same structure, described by `docs/schema-v1.json`;
`tests/fixtures/definitions/` has complete examples.

To show a calculator on another page, transclude it from the page that
defines it (`<onlyinclude>`, labeled section transclusion). The copy is
not a second definition.

## How values are computed

- Each input is a variable: the entered number in the canonical (first) unit,
  the points of the selected option of a choice, the points of a checked
  boolean (0 when unchecked).
- Outputs are computed in order and become variables for the outputs that
  follow, with their unrounded value.
- An output without a formula is the sum of the points of the inputs shown
  (booleans, choices, numbers with bands): a score needs no formula.
- The displayed value is rounded half away from zero to the output's
  `decimals`, and the ranges are matched against that rounded value.
- A range bound (`max`: value ≤ bound, `below`: value < bound) is a number or
  an expression, so a threshold can depend on another input.
- A number can be worth points by band (`inputN_bandK_max` or `_below`, and
  `inputN_bandK_points`; the last band may be open-ended): the first band
  that admits the value gives the points. They are added to a score like the
  points of a choice, shown next to the field, and available to formulas as
  `<name>_points`.
- `inputN_show_if` is an expression over the inputs that precede it: the
  input is shown only while it is true. Hidden, it counts for nothing (0 for
  a boolean, no value otherwise), and so does whatever was entered in it.
- `inputN_repeat = <group>` makes an input part of a row the reader can add
  any number of times (one per drug, per measurement, per lesion):
  consecutive inputs with the same group name form the row. Such an input
  has one value per row, which formulas reach through `sum(x)`, `mean(x)`,
  `count(x)` (rows where `x` is not 0), `smallest(x)` and `largest(x)`; the
  argument is an expression evaluated for each row, as in
  `sum(drug * dose)`. Rows left empty are ignored; a row half filled in
  holds the result back. In a test, the value in row K is written
  `name#K=value`. A repeated input cannot have `show_if` or bands, and is
  left out of the automatic sum of an output without a formula.
- `inputN_type = date` is a date picked in a calendar. In formulas a date is
  a number of days (since 1970-01-01), so two dates can be subtracted and
  days added to a date. `today` is the date of the day where the reader is;
  `years(from, to)` and `months(from, to)` count complete calendar years
  and months, the way an age is counted; `date(year, month, day)` is a fixed
  date. `outputN_type = date` displays the result of a formula as a date
  (`lmp + 280`). In a test a date is written `YYYY-MM-DD`, and
  `today=YYYY-MM-DD` sets the day the test is deemed to run on: a test of a
  formula that uses `today` has no result without it. Dates have no time of
  day and no time zone.
- A reference table (the LMS parameters of a growth curve by age, normal
  values, doses by weight) is defined by `tableN_name`, `tableN_columns`
  (`month; l; m; s`) and `tableN_rows` (one row per line, numbers separated
  by semicolons). Its first column is the key and grows from row to row.
  `lookup(table, column, key)` reads a column at a key, interpolating
  linearly between two rows; outside of the table there is no result.
  `phi(z)` is the standard normal distribution function, which turns a
  z-score into a percentile: `100 * phi(z)`.
- `outputN_inline = yes` displays an output on the line of the output before
  it: "15 weeks" "and 3 days".
- `outputN_type = text` makes an output a conclusion chosen by conditions:
  the first range whose `outputN_rangeK_when` is true is displayed; the last
  range may have no condition and is then the "otherwise" case. While a
  condition cannot be evaluated (an answer is missing), nothing is shown. In
  tests, and as a variable for later outputs, its value is the number of the
  range (`=> advice=2`).
- A decision rule is an output whose formula yields 0 or 1
  (`if(a >= 5 and b, 1, 0)`), with one range per verdict;
  `outputN_hide_value = yes` then shows the verdict without the number.

### Expression language

Numbers (decimal point), variables, `+ - * / ^`, parentheses, comparisons
(`== != < <= > >=`), `and`, `or`, `not`, `true`, `false`, and the functions
`sqrt ln log10 exp abs floor ceil round(x[, decimals]) min max if(condition,
then, else)`, `date(year, month, day) years(from, to) months(from, to)`,
`lookup(table, column, key) phi(z)`, plus
`sum mean count smallest largest` over the rows of a repeated group.
Function names and `today` cannot be used as variable names. Anything without a finite real result is an error, never `NaN`.

The language is implemented twice, on purpose: in PHP
(`includes/Expression/`), to run the tests embedded in a definition when a
page is saved, and in JavaScript
(`resources/ext.medicalCalculators/expression.js`), to compute in the
browser. **Any change must be made in both**; `tests/fixtures/expressions.json`
is run against both implementations.

### Units

The first unit of an input or output is the one formulas, limits, ranges and
tests are expressed in. Other units convert to it with
`canonical = displayed × factor + offset`. A unit may belong to a system
(`si` or `us`); `$wgMedicalCalculatorsDefaultUnitSystem` picks the system
displayed by default. A gear button at the bottom of a calculator opens the
reader's unit preferences (kept in a cookie, applied to every calculator), and
the unit of each field can still be changed on its own, so units may be mixed.

## Appearance

A calculator is drawn in a plain Codex-styled box. To make it look like the
wiki's own boxes, name their class in `$wgMedicalCalculatorsBoxClass` (for
instance `'wikimedica-box'`): the class is put on the calculator and the
extension's own border, background, margins and width are dropped.

## Safeguards

- Validation is strict: unknown parameters and properties are errors.
- Every definition must embed at least one test (inputs → expected outputs).
- A page that defines an invalid calculator (schema error, failing test,
  identifier already used in the page or on another page) cannot be saved; disable with
  `$wgMedicalCalculatorsBlockInvalidSave = false`. Previewing shows the errors.
- The identifier must be written literally (`id = …`, `"id": "…"`) for the
  page to count as the one defining the calculator. Produced by a parser
  function or split by a comment, it makes the calculator pass for a
  transclusion: it is displayed, but not indexed, not checked for
  uniqueness, and it does not block the save.
- In the browser, a calculator runs its embedded tests before accepting any
  input and disables itself if they fail.
- Values entered by readers never leave the browser.

## Finding a calculator

An identifier names one calculator on the whole wiki. Each calculator a page
defines is recorded as a page property (`medcalc:<identifier>`), which
MediaWiki keeps up to date by itself; `CalculatorLookup` finds the page from
the identifier. A second page defining the same identifier gets an error and
cannot be saved. The pages that define calculators are also in the tracking
category; pages that merely transclude one get neither the property nor the
category.

Only the pages of the namespaces in `$wgMedicalCalculatorsNamespaces` (the
main namespace by default) define calculators. Elsewhere, on a user page for
instance, a calculator is validated and displayed, but it is not recorded:
its identifier stays free and the API does not serve it.

## API

`action=medicalcalculator` serves calculators to the tools that run them
outside of the wiki.

- `api.php?action=medicalcalculator` lists the calculators of the wiki
  (identifier and defining page). When ApprovedRevs manages the page, only if
  it has an approved revision.
- `api.php?action=medicalcalculator&id=<identifier>` returns the definition
  as validated when the page was saved (inputs, formulas, interpretation,
  embedded tests), with the page, the revision it comes from and whether
  that revision is an approved one.
- `api.php?action=medicalcalculator&schema=1` returns the JSON Schema of the
  definitions, `docs/schema-v1.json` as the wiki holds it, and nothing else.

The list and the definitions also give `version`, the version of the
extension: a program that runs a copy of the engine compares it to the one
its copy comes from.

When the ApprovedRevs extension manages the page, the definition is the one
of the approved revision, never of a later unreviewed edit; a page without
an approved revision gets the error `notapproved`. Texts are the wikitext
the author wrote, `<ref>` tags included, whichever way the definition is
written: the rendered page and its raw wikitext are available from
`action=parse` and `action=query`. Reading
follows the read permission of the page.

### Running a calculator outside the wiki

Do not rewrite the formulas: reuse the engine. `engine.js` and
`expression.js` depend on neither MediaWiki nor the page, and run as they are
in Node or a browser (`includes/Calculator.php` is the same engine in PHP).

```js
const { Calculator } = require( './resources/ext.medicalCalculators/engine.js' );
const calculator = new Calculator( definition ); // as served by the API
if ( calculator.runTests().length === 0 ) {
	const results = calculator.compute( calculator.getVariables( { weight: 70, height: 175 } ) );
	// results.bmi: { raw: 22.857…, value: 22.9, range: 2, error: null }
	// Its interpretation: definition.outputs[ 0 ].ranges[ 2 ].label
}
```

- Do not use a calculator whose embedded tests fail: the page does not.
- A checkbox is given as `true` or `false` (or 1 and 0), a choice as the
  points of the selected option, a number in the first unit of the input, a
  date as YYYY-MM-DD, the rows of a repeated group as one array per input.
  A checkbox left out is not ticked; anything else left out has no value.
- Formulas that use the date of the day need it as `today`.
- An output that misses a value has `value: null` and an `error` code
  (`missing-value`): show nothing rather than a number.

### Versions

The `schema` field of a definition is the version of its format. Within a
version, the format only grows: a new extension may add optional fields and
functions, but never changes the meaning of a field, removes one or makes one
required; that would be a new version. So:

- Take `engine.js`, `expression.js` and the schema from the same version of
  the extension, and update them together.
- A definition written for a newer extension can use what an older copy does
  not know: the schema refuses the field, a formula does not parse (the
  constructor of `Calculator` throws an `ExpressionError`) or a test fails.
  Set that calculator aside, keep the others, and update the copy;
  `version` in the responses of the API tells when.
- A definition whose `schema` is a version you do not know is set aside the
  same way.

## Not there yet

- Structured references.
- TemplateData for the wrapper template; visual editor support.
- FHIR export.
- Times of day and durations in hours.

## Tests

```sh
composer phpunit -- extensions/MedicalCalculators/tests/phpunit/unit
node --test extensions/MedicalCalculators/tests/node/*.test.js
```
