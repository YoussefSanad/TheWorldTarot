{{-- Text, not HTML. Escaping here corrupts, so every value is echoed raw. #45 --}}
Order #{!! $order->id !!} has been paid.

From: {!! $from !!}
Total: {!! $order->currency !!} {!! \App\Support\Money::toMajor($order->total_amount) !!}
{{-- A One Card reading handed to her by hand, #142. Never the reading's
     words: they are not emailed, and a half-written one stays on the row. --}}
@if ($handedOverBecause)

The One Card Reading could not be written automatically: {!! $handedOverBecause !!}
@endif

@foreach ($readings as $reading)
- {!! $reading->orderLine->displayName() !!}{!! $reading->orderLine->quantity > 1 ? ' x'.$reading->orderLine->quantity : '' !!}
@foreach ($reading->cards as $card)
  Card drawn: {!! $card->name !!}, {!! $card->pivot->reversed ? 'reversed' : 'upright' !!}
@endforeach
@if ($reading->question)
  Their question: {!! $reading->question !!}
@else
  No question was asked.
@endif
@endforeach

{{-- Was "Mark it as fulfilled in the admin panel", which stopped being true
     in B4 (#70) when delivery moved onto the Readings screen and became one
     stamp per reading rather than one per order. Corrected 3 September 2026,
     in the words the panel's own confirmation uses. --}}
Mark each one delivered on the Readings screen once you have sent it. The order
finishes itself when everything on it has gone.
