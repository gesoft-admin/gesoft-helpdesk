{{--
    "Switch to chat" in the More Actions menu of an email conversation that an
    application user owns. The provider decides when it shows; operator.js asks
    before it changes anything, in the words carried here. Inside a <ul>, so an
    <li>.
--}}
<li>
    <a href="#" class="gesoft-chat-to-chat" data-conversation-id="{{ $conversation->id }}"
       data-confirm="{{ __('Switch this conversation to chat? Your replies then reach the customer in the application, and also by email if they have left.') }}"
       data-ok="{{ __('Switch to chat') }}">
        <i class="glyphicon glyphicon-comment"></i> {{ __('Switch to chat') }}
    </a>
</li>
