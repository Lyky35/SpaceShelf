@php
    use OGame\GameObjects\Models\Abstracts\GameObject;
    use OGame\GameObjects\Models\Techtree\TechtreeLayout;
    /** @var GameObject $object */
    /** @var TechtreeLayout $layout */
@endphp

<div id="technologytree" data-title="{{ __('t_ingame.techtree.page_title') }} - {{ $object->title }}">
    @include('ingame.techtree.partials.nav', ['currentAction' => 'technologytree', 'objectId' => $object->id])
    <div class="content technologytree">
        @if ($object->hasRequirements())
        <style>
            #technologytree .tree-scroll { overflow-x: auto; contain: inline-size; }
            #technologytree .graph { position: relative; }
            #technologytree .graph .techtreeNode,
            #technologytree .graph .label { position: absolute; transform: translate(-50%, -50%); }
            #technologytree .graph .techImage { display: block; margin: 0; }
            #technologytree .graph .techImage a { display: block; box-sizing: border-box; width: var(--icon-size); height: var(--icon-size); }
            #technologytree .graph .label { pointer-events: none; white-space: nowrap; }
            #technologytree .graph .edge-met { color: #015100; }
            #technologytree .graph .edge-missing { color: #510009; }
            #technologytree .graph svg g:hover { color: #ff0; }
        </style>
        <div class="tree-scroll">
            <div class="graph" style="width: {{ $layout->width }}px; height: {{ $layout->height }}px; --icon-size: {{ TechtreeLayout::ICON_SIZE }}px">
                <svg width="{{ $layout->width }}" height="{{ $layout->height }}" aria-hidden="true">
                    @foreach ($layout->edges as $edge)
                        @php
                            $source = $layout->nodes[$edge['source']]['requirement'];
                            [$endX, $endY] = $edge['points'][array_key_last($edge['points'])];
                        @endphp
                        <g class="{{ $source->levelCurrent >= $source->levelRequired ? 'edge-met' : 'edge-missing' }}">
                            <polyline points="{{ implode(' ', array_map(fn ($point) => implode(',', $point), $edge['points'])) }}"
                                      fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/>
                            <path transform="translate({{ $endX }} {{ $endY }})" d="M0 0l-5 9 5-2 5 2z" fill="currentColor"/>
                        </g>
                    @endforeach
                </svg>
                @foreach ($layout->edges as $edge)
                    @php
                        $source = $layout->nodes[$edge['source']]['requirement'];
                        $met = $source->levelCurrent >= $source->levelRequired;
                        $labelX = $edge['points'][array_key_last($edge['points'])][0];
                    @endphp
                    <span class="label {{ $met ? 'hasRequirements' : 'hasNotRequirements' }}" style="left: {{ $labelX }}px; top: {{ $edge['labelY'] }}px">{{ $met ? $source->levelRequired : $source->levelCurrent . '/' . $source->levelRequired }}</span>
                @endforeach
                @foreach ($layout->nodes as $node)
                    @include('ingame.techtree.partials.techtree_node', ['object' => $node['requirement']->gameObject, 'required_level' => $node['requirement']->levelRequired, 'current_level' => $node['requirement']->levelCurrent])
                @endforeach
            </div>
        </div>
        @else
            <p class="hint">
                {{ __('t_ingame.techtree.no_requirements') }}
            </p>
        @endif
    </div>
</div>

<script type="text/javascript">
    $(
        function(){
            initOverlayName();
        }
    );
</script>
