{{-- Payment reminder: WhatsApp click-to-chat with the message prefilled, or copy. Both are logged.
     Expects $distributor, $text, optional $invoice, $last (latest reminder), $id. --}}
@php($id = $id ?? 'remind')
@php($wa = $distributor->whatsappNumber())
<dialog id="{{ $id }}" class="modal-x wide" aria-labelledby="{{ $id }}-t">
  <form class="dlg-inner" method="post" action="{{ route('erp.finance.remind', $distributor) }}" target="_blank" rel="noopener" data-reminder-form>
    @csrf
    @isset($invoice)<input type="hidden" name="invoice_id" value="{{ $invoice->id }}">@endisset
    <div class="dlg-head">
      <div><h2 id="{{ $id }}-t">Payment reminder{{ isset($invoice) ? ' · '.$invoice->number : '' }}</h2>
        <p>{{ $distributor->business_name }} · @if($wa)WhatsApp <b class="mono">+{{ $wa }}</b>@else<span class="text-danger">No valid mobile number saved — WhatsApp will ask you to choose the contact.</span>@endif</p></div>
      <button type="button" class="icon-btn" data-close aria-label="Close"><x-icon name="x"/></button>
    </div>
    <div class="dlg-body">
      @if(! empty($last))<div class="callout mb-3"><x-icon name="clock" size="sm"/>Last reminder: {{ $last->created_at->format('d M Y, H:i') }} by {{ $last->sender?->name ?? 'System' }} via {{ $last->channel === 'whatsapp' ? 'WhatsApp' : 'copied message' }}.</div>@endif
      <label class="form-label" for="{{ $id }}-msg">Message (you can edit it before sending)</label>
      <textarea id="{{ $id }}-msg" name="message" class="form-control reminder-text" rows="14" maxlength="4000" required>{{ $text }}</textarea>
      <div class="small text-muted mt-2" data-reminder-status aria-live="polite"></div>
    </div>
    <div class="dlg-foot">
      <button type="button" class="btn btn-light" data-close>Close</button>
      <button type="button" class="btn btn-light" data-copy-reminder><x-icon name="file" size="sm"/>Copy message</button>
      <button type="submit" name="channel" value="whatsapp" class="btn btn-success"><x-icon name="send" size="sm"/>Send on WhatsApp</button>
    </div>
  </form>
</dialog>
