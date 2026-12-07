{{-- SpaceShelf fork-original alliance info overlay window (best-effort design,
     NOT documented upstream): fragment loaded into the in-game overlay dialog
     from the galaxy alliance tooltip (same mechanism as the diplomacy and
     missile-attack overlays), replacing the standalone page + new browser tab.
     The standalone ingame.alliance.info page stays for other entry points. --}}
<div id="allianceInfoOverlay" data-title="{{ __('t_ingame.alliance.info_title') }}">
    <style>
        #allianceInfoOverlay td, #allianceInfoOverlay th {
            background-color: #0D1014;
            font: 12px Verdana, Arial, SunSans-Regular, Sans-Serif;
            text-align: center;
        }

        #allianceInfoOverlay .allyText {
            padding: 5px;
            text-align: left;
        }
    </style>

    <center>
        <table width="519" cellpadding="0" cellspacing="0">
            <tbody>
                <tr>
                    <td style="background-color:#13181D; font-weight:bold;" colspan="2">
                        {{ __('t_ingame.alliance.info_title') }}
                    </td>
                </tr>
                @if($alliance->logo_url)
                    <tr>
                        <td colspan="2">
                            <img src="{{ $alliance->logo_url }}" class="allylogo" alt="{{ __('t_ingame.alliance.logo') }}" style="image-orientation: from-image;">
                        </td>
                    </tr>
                @endif
                <tr>
                    <td>{{ __('t_ingame.alliance.tag') }}</td>
                    <td>
                        {{ $alliance->alliance_tag }}
                    </td>
                </tr>
                <tr>
                    <td>{{ __('t_ingame.alliance.name') }}</td>
                    <td>
                        {{ $alliance->alliance_name }}
                    </td>
                </tr>
                <tr>
                    <td>{{ __('t_ingame.alliance.member') }}</td>
                    <td>
                        {{ $memberCount }}
                    </td>
                </tr>
                <tr>
                    <td>{{ __('t_ingame.alliance.highscore') }}</td>
                    <td>
                        {{ $allianceRank ?? '-' }}
                    </td>
                </tr>
                @if($alliance->external_text)
                    <tr>
                        <td colspan="2" height="100" class="textLeft allyText" id="allianceInfoOverlayText">
                            {{ $alliance->external_text }}
                        </td>
                    </tr>
                @endif
                @if($alliance->homepage_url)
                    <tr>
                        <td>{{ __('t_ingame.alliance.homepage') }}</td>
                        <td>
                            {{-- Fork decision: the standalone page routes the homepage through the
                                 vanilla redir.php confirmation, but that script does not exist in
                                 this fork. Link out directly instead — only for http(s) targets, so
                                 a javascript:/data: URL saved in the alliance settings can never
                                 become a clickable link here. --}}
                            @if(preg_match('#^https?://#i', $alliance->homepage_url))
                                <a href="{{ $alliance->homepage_url }}" target="_blank" rel="noopener noreferrer">{{ $alliance->homepage_url }}</a>
                            @else
                                {{ $alliance->homepage_url }}
                            @endif
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>

        @if($canApply)
            <center style="margin-top: 20px;">
                <button class="btn_blue" id="allianceInfoOverlayApplyBtn" style="padding: 5px 20px;">
                    {{ __('t_ingame.alliance.apply_title') }}
                </button>
            </center>
        @endif
    </center>
</div>

@include('ingame.shared.buddy.bbcode-parser')

<script type="text/javascript">
(function($) {
    // Parse BBCode in the alliance text with the same sanitising parser the
    // standalone alliance info page uses (the galaxy page ships it too; the
    // redefinition is harmless and keeps this fragment self-contained).
    var allianceTextElement = document.getElementById('allianceInfoOverlayText');
    if (allianceTextElement && typeof window.buddyBBCodeParser === 'function') {
        var rawText = allianceTextElement.textContent.trim();
        if (rawText) {
            allianceTextElement.innerHTML = window.buddyBBCodeParser(rawText);
        }
    }

    // Apply button: confirm, submit the application, then close the overlay
    // window (the standalone page cannot window.close() here — it is not a
    // tab of its own).
    $('#allianceInfoOverlayApplyBtn').on('click', function() {
        errorBoxDecision(
            @json(__('t_ingame.shared.caution')),
            @json(__('t_ingame.alliance.apply_confirm')),
            @json(__('t_ingame.shared.yes')),
            @json(__('t_ingame.shared.no')),
            function() {
                $.ajax({
                    url: '{{ route('alliance.apply') }}',
                    type: 'POST',
                    data: {
                        alliance_id: {{ $alliance->id }},
                        message: '',
                        _token: '{{ csrf_token() }}'
                    },
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            fadeBox(response.message || @json(__('t_ingame.alliance.msg_apply_success')), false);
                            $('#allianceInfoOverlay').parents('.ui-dialog').find('.ui-dialog-titlebar-close').trigger('click');
                        } else {
                            fadeBox(response.message || @json(__('t_ingame.alliance.msg_apply_error')), true);
                        }
                    },
                    error: function(xhr) {
                        var errorMessage = @json(__('t_ingame.alliance.msg_apply_error'));
                        if (xhr.responseJSON && xhr.responseJSON.message) {
                            errorMessage = xhr.responseJSON.message;
                        }
                        fadeBox(errorMessage, true);
                    }
                });
            }
        );
    });
})(jQuery);
</script>