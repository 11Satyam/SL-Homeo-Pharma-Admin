{{-- Delete button: a one-button form confirmed in the app's dialog. `confirm` explains what happens; `reason` adds a required reason field (opens a dialog instead). --}}
@props(['action', 'confirm', 'label' => 'Delete', 'menu' => false, 'reason' => false, 'id' => null])
@if($reason)
  @php($mid = $id ?? 'del-'.substr(md5($action), 0, 8))
  <button type="button" {{ $attributes->merge(['class' => $menu ? 'mi danger' : 'btn btn-sm btn-outline-danger']) }} data-open="{{ $mid }}"><x-icon name="trash" size="sm"/>{{ $label }}</button>
  @push('modals')
  <x-erp.modal :id="$mid" :title="$label" :subtitle="$confirm" :action="$action" :submit="$label" submit-class="btn-danger">
    <x-erp.field :form="$mid" name="reason" label="Reason" required maxlength="255" placeholder="e.g. Entered twice by mistake"/>
  </x-erp.modal>
  @endpush
@else
  <form method="post" action="{{ $action }}" class="{{ $menu ? '' : 'd-inline' }}" data-confirm="{{ $confirm }}" data-confirm-ok="{{ $label }}" data-tone="danger">@csrf
    <button {{ $attributes->merge(['class' => $menu ? 'mi danger' : 'btn btn-sm btn-outline-danger']) }}><x-icon name="trash" size="sm"/>{{ $label }}</button>
  </form>
@endif
