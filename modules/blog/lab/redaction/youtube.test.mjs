import test from 'node:test';
import assert from 'node:assert/strict';
import { youtubeId, youtubeSrc } from './youtube.js';

const id = 'aB7-cD_8910';
const embed = 'https://www.youtube-nocookie.com/embed/' + id;

test('links lose parameters and always produce a fresh privacy-enhanced embed', () => {
    for (const link of [
        'https://youtube.com/watch?v=' + id,
        '  https://www.youtube.com/watch?list=q&v=' + id + '&start=3#t=2 ',
        'https://m.youtube.com/shorts/' + id + '?si=x',
        'www.youtube.com/embed/' + id,
        'http://youtube.com/live/' + id + '/',
        '//youtu.be/' + id + '?t=10',
        'https://youtube-nocookie.com/embed/' + id,
        embed + '?autoplay=1',
    ]) {
        assert.equal(youtubeId(link), id, link);
        assert.equal(youtubeSrc(youtubeId(link)), embed);
    }
});

test('only the single actual iframe src is read, even among other quoted attributes', () => {
    for (const pasted of [
        '<iframe width="560" height="315" src="' + embed + '?si=abc" title="Video" allow="autoplay; encrypted-media" allowfullscreen></iframe>',
        "<IFRAME\nSRC = 'https://m.youtube.com/watch?list=x&amp;v=" + id + "'\nloading='lazy'></IFRAME>",
        '<iframe title="src=\'https://example.test/\'" src="' + embed + '" onload="ignored()"></iframe>',
    ]) {
        assert.equal(youtubeSrc(youtubeId(pasted)), embed);
    }
});

test('unrelated hosts, ambiguous IDs, extra markup and fake src attributes are refused', () => {
    for (const input of [
        null, [], {}, 123, '', 'not a link',
        'javascript:' + embed, 'data:text/html,' + embed,
        'https://www.youtube.com.example.test/embed/' + id,
        'https://example.test@www.youtube.com/embed/' + id,
        'https://youtube.com@evil.test/watch?v=' + id,
        'https://youtube-nocookie.com/watch?v=' + id,
        'https://youtube.com/watch?v=' + id + '&v=' + id,
        'https://youtu.be/' + id + 'x', 'https://youtu.be/' + id + '/extra',
        'https://youtube.com/shorts/abc', 'https://youtube.com/embed/../' + id,
        '<iframe data-src="' + embed + '"></iframe>',
        '<iframe title="src=\'' + embed + '\'"></iframe>',
        '<iframe src="' + embed + '" src="' + embed + '"></iframe>',
        '<iframe src="' + embed + '" srcdoc="other"></iframe>',
        '<iframe src="' + embed + '"></iframe><script></script>',
    ]) assert.equal(youtubeId(input), null, String(input));
});

test('youtubeSrc only accepts CORE video IDs', () => {
    for (const input of [null, [id], 12345678901, ' ' + id, id + '\n', id + '?a=1', embed, 'aB7-cD_89/0']) {
        assert.equal(youtubeSrc(input), null);
    }
    assert.equal(youtubeSrc(id), embed);
});
