{{-- Fork-original diplomacy window (best-effort design, NOT documented
     upstream): neutral/war state between player accounts. Alliance mates
     see the blue "Part of Alliance" notice instead of controls. Declared
     wars are locked for their full duration (no peace action). --}}
<div id="diplomacy" data-title="{{ __('t_ingame.galaxy.diplomacy_title') }}">
    @if(!empty($error))
        <div class="diplomacy-error-box">
            <p class="error">{{ $error }}</p>
        </div>
    @else
        <div class="diplomacy-target">
            {{ __('t_ingame.galaxy.diplomacy_target', ['player' => $target_player_name]) }}
            <span class="diplomacy-coords">[{{ $target_coords }}]</span>
        </div>

        <div class="diplomacy-state">
            @if($status === 'part_of_alliance')
                <span class="diplomacy-allied">{{ __('t_ingame.galaxy.diplomacy_part_of_alliance') }}</span>
                <div class="diplomacy-hint">{{ __('t_ingame.galaxy.diplomacy_alliance_hint') }}</div>
            @elseif($status === 'war')
                <span class="diplomacy-war">{{ __('t_ingame.galaxy.diplomacy_at_war', ['until' => $war_end]) }}</span>
                <div class="diplomacy-hint">{{ __('t_ingame.galaxy.diplomacy_war_hint', ['days' => (int) config('bots.war.diplomacy.war_days', 7)]) }}</div>
            @else
                <span class="diplomacy-neutral">{{ __('t_ingame.galaxy.diplomacy_neutral') }}</span>

                <form method="post" action="{{ route('galaxy.diplomacy.set') }}" id="diplomacyForm">
                    @csrf
                    <input type="hidden" name="galaxy" value="{{ $galaxy }}">
                    <input type="hidden" name="system" value="{{ $system }}">
                    <input type="hidden" name="position" value="{{ $position }}">
                    <input type="hidden" name="type" value="{{ $type }}">

                    <div class="diplomacy-hint">{{ __('t_ingame.galaxy.diplomacy_war_hint', ['days' => (int) config('bots.war.diplomacy.war_days', 7)]) }}</div>
                    <input type="submit" class="btn_blue" value="{{ __('t_ingame.galaxy.diplomacy_declare_war') }}">
                </form>
            @endif
        </div>
    @endif
</div>

<script type="text/javascript">
(function($) {
    $('#diplomacyForm').on('submit', function(e) {
        e.preventDefault();

        var $form = $(this);
        var $submitBtn = $form.find('input[type="submit"]');
        $submitBtn.prop('disabled', true);

        $.ajax({
            url: $form.attr('action'),
            type: 'POST',
            data: $form.serialize(),
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    fadeBox(response.message || '', 0);

                    if (typeof getAjaxEventbox === 'function') {
                        getAjaxEventbox();
                    }

                    setTimeout(function() {
                        $('#diplomacy').closest('.overlayDiv').dialog('close');
                        if (typeof reloadGalaxy === 'function') {
                            reloadGalaxy();
                        }
                    }, 1200);
                } else {
                    fadeBox(response.error || @json(__('t_ingame.galaxy.diplomacy_failed')), 1);
                    $submitBtn.prop('disabled', false);
                }
            },
            error: function(xhr) {
                var errorMessage = @json(__('t_ingame.galaxy.diplomacy_failed'));

                if (xhr.responseJSON && xhr.responseJSON.error) {
                    errorMessage = xhr.responseJSON.error;
                }

                fadeBox(errorMessage, 1);
                $submitBtn.prop('disabled', false);
            }
        });
    });

    // Set dialog title
    setTimeout(function() {
        var $dialog = $('#diplomacy').closest('.ui-dialog');
        if ($dialog.length > 0) {
            $dialog.find('.ui-dialog-title').text(@json(__('t_ingame.galaxy.diplomacy_title')));
        }
    }, 100);
})(jQuery);
</script>

<style>
#diplomacy {
    padding: 15px;
    text-align: center;
    font-size: 12px;
    min-width: 380px;
}

#diplomacy .diplomacy-target {
    color: #848484;
    font-size: 13px;
    margin-bottom: 10px;
}

#diplomacy .diplomacy-coords {
    color: #6f9fc8;
}

#diplomacy .diplomacy-state {
    margin: 10px 0;
}

#diplomacy .diplomacy-neutral {
    color: #b5b5b5;
    font-size: 14px;
}

#diplomacy .diplomacy-war {
    color: #ff6b6b;
    font-size: 14px;
    font-weight: bold;
}

#diplomacy .diplomacy-allied {
    color: #6b9ff5;
    font-size: 14px;
    font-weight: bold;
}

#diplomacy .diplomacy-hint {
    color: #848484;
    font-style: italic;
    font-size: 11px;
    margin: 10px 0;
}

#diplomacy .btn_blue {
    margin-top: 5px;
}

#diplomacy .diplomacy-error-box {
    background: #3d1a1a;
    border: 1px solid #ff6b6b;
    padding: 15px;
    border-radius: 4px;
}

#diplomacy .diplomacy-error-box p.error {
    color: #ff6b6b;
    margin: 0;
}
</style>
