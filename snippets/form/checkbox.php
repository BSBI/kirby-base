<?php /** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

if (!isset($id)) :
    throw new Exception('checkbox snippet: $id not provided');
endif;

if (!isset($name)) :
    throw new Exception('checkbox snippet: $name not provided');
endif;

if (!isset($value)) :
    throw new Exception('checkbox snippet: $value not provided');
endif;

if (!isset($selectedValue)) :
    $selectedValue = '';
endif;

$labelClass = '';

if (!isset($checkboxOrRadio)) :
    $checkboxOrRadio = 'checkbox';
endif;

if (!isset($labelLayout)) :
    $labelLayout = 'normal';
    $labelClass = 'form-check-label';
elseif ($labelLayout === 'small') :
    $labelClass = 'form-check-label fs-6';
elseif ($labelLayout === 'badge') :
    $labelClass = 'badge';
endif;

if (!isset($foregroundColour)) :
    $foregroundColour = 'white';
endif;

if (!isset($checked)) :
    $checked = (str_contains($selectedValue, $value))||($value === '' && $selectedValue === '') ? 'checked' : '';
else:
    $checked = $checked ? 'checked' : '';
endif;

if (!isset($rounded)||!$rounded) :
    $rounded = '';
else:
    $rounded = 'rounded';
endif;


// $hangingIndent: a label that wraps lines up under its own first line rather
// than running back under the box. The label is a block beside the floated box
// (overflow-hidden starts a new formatting context), so the box keeps
// Bootstrap's alignment with the first line. Horizontal spacing only: a block's
// vertical padding would push the text below the box.
$labelSpacing = 'p-1 m-1';
if (!empty($hangingIndent)) :
    $labelClass .= ' d-block overflow-hidden';
    $labelSpacing = 'px-1 mx-1';
endif;

if ($labelLayout !== 'badge') : ?>
<div class="form-check">
<?php endif ?>


<input
    type="<?=$checkboxOrRadio?>"
    name="<?=$name?>"
    id="<?=$id?>"
    value="<?=$value ?>"
    class="form-check-input p-2 m-1"
    <?=$checked ?>
    <?php if (!empty($required)) : ?>required<?php endif; ?>
>
<?php if (isset($label)) :
    if (!isset($labelTitle)) :
        $labelTitle = '';
    endif;
?>
<label
    for="<?=$id?>"
    <?php if (isset($backgroundColour)) : ?>
    style=" background-color: <?=$backgroundColour?>; color: <?=$foregroundColour?>;"
    <?php endif ?>
    title="<?=$labelTitle?>"
    class="<?=$labelSpacing?> <?=$labelClass?> <?=$rounded?>"
>
    <?=$label ?>
</label>
<?php if (isset($description)) : ?>
    <small id="helpBlock" class="form-text text-muted">
        <?=$description?>
    </small>
    <?php endif;
endif;
if ($labelLayout !== 'badge') : ?>
</div>
<?php endif ?>
