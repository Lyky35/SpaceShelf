{{-- BBCode parser for buddy request / alliance application / alliance text previews.

     SECURITY: the result is inserted via innerHTML/.html() (the source values
     live in free-text DB fields: alliance texts, application texts, buddy
     request messages). The raw text is HTML-escaped BEFORE any BBCode is
     converted, so no attacker-controlled markup can survive; the [color=]
     value is whitelisted and [url=] only accepts http(s)/mailto targets.
     Do not remove the escaping without re-reviewing every call site.
--}}
<script type="text/javascript">
    // BBCode parser for buddy request previews
    window.buddyBBCodeParser = function(text) {
        if (!text) return '';
        // Neutralize HTML first: everything below only ever adds tags itself.
        var html = String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
        // Only link to schemes that cannot execute script (javascript:, data:,
        // vbscript: etc. drop the tag and keep the plain text).
        var safeUrl = function(url) {
            return /^(https?:\/\/|mailto:)[^\s"']*$/i.test(url) ? url : null;
        };
        // CSS color values only: #rgb/#rrggbb(a) or plain color names.
        var safeColor = function(color) {
            return /^(#[0-9a-f]{3,8}|[a-z]+)$/i.test(color) ? color : null;
        };
        html = html
            .replace(/\[b\](.*?)\[\/b\]/gi, '<strong style="font-weight:bold">$1</strong>')
            .replace(/\[i\](.*?)\[\/i\]/gi, '<em style="font-style:italic">$1</em>')
            .replace(/\[u\](.*?)\[\/u\]/gi, '<span style="text-decoration:underline">$1</span>')
            .replace(/\[s\](.*?)\[\/s\]/gi, '<span style="text-decoration:line-through">$1</span>')
            .replace(/\[sup\](.*?)\[\/sup\]/gi, '<sup>$1</sup>')
            .replace(/\[sub\](.*?)\[\/sub\]/gi, '<sub>$1</sub>');
        html = html.replace(/\[color=([^\]]*)\](.*?)\[\/color\]/gi, function(match, color, body) {
            var checked = safeColor(color);
            return checked ? '<span style="color:' + checked + '">' + body + '</span>' : body;
        });
        html = html.replace(/\[url=([^\]]*)\](.*?)\[\/url\]/gi, function(match, url, body) {
            var checked = safeUrl(url);
            return checked
                ? '<a href="' + checked + '" target="_blank" rel="nofollow noopener noreferrer" style="color:#6f9fc8;text-decoration:underline">' + body + '</a>'
                : body;
        });
        html = html.replace(/\[url\]([^\]]*)\[\/url\]/gi, function(match, url) {
            var checked = safeUrl(url);
            return checked
                ? '<a href="' + checked + '" target="_blank" rel="nofollow noopener noreferrer" style="color:#6f9fc8;text-decoration:underline">' + checked + '</a>'
                : url;
        });
        html = html
            .replace(/\[size=(\d+)\](.*?)\[\/size\]/gi, '<span style="font-size:$1px">$2</span>')
            .replace(/\n/g, '<br>');
        return '<div style="color:#fff;padding:5px">' + html + '</div>';
    };
</script>
