"""Read a phpMyAdmin WordPress dump without executing SQL. Emit selected public discussions only."""
import argparse
import csv
import html
import json
import re
from collections import Counter
from urllib.parse import urlsplit


def clean(text):
    text = re.sub(r'<(?:br\b[^>]*|/p|/li|/div)>', '\n', text, flags=re.I)
    text = html.unescape(re.sub(r'<[^>]+>', '', text)).replace('\xa0', ' ')
    # Book product IDs can otherwise be mistaken for phone numbers.
    text = re.sub(r'(https?://www\.amazon\.co\.uk/[\w-]+/dp/\d{10}\b)|'
                  r'[\w.+-]+@[\w.-]+\.\w+|(?:\+?\d[\s().-]*){10,}',
                  lambda match: match[1] or '[contact removed]', text)
    return re.sub(r'\n{3,}', '\n\n', text).strip()


def resource_link(match):
    # Keep the destination visible even when WordPress used descriptive anchor text.
    label = match['label']
    url = html.unescape(match['href']).strip()
    try:
        parts = urlsplit(url)
        if (parts.scheme not in ('http', 'https') or not parts.hostname or parts.username is not None
                or parts.hostname.endswith('.kinsta.cloud') or re.search(r'[\s<>\\]', url)):
            return label
    except ValueError:
        return label
    if parts.query.startswith('fbclid='):
        url = parts._replace(query='').geturl()
    visible = clean(label)
    if not visible or re.match(r'^(?:https?://|www\.)', visible, re.I):
        return label
    if visible.rstrip('/') == url.split('://', 1)[1].rstrip('/'):
        return label
    return f'{label} ({html.escape(url)})'


def clean_body(text):
    text = re.sub(r"""<a\b[^>]*?\shref\s*=\s*(['"])(?P<href>.*?)\1[^>]*>(?P<label>.*?)</a>""",
                  resource_link, text, flags=re.I | re.S)
    return clean(text)


def category(title):
    for pattern, label in [
        ('exam|grade|abrsm|trinity|rockschool|rsl ', 'Exams & grades'),
        ('sing|vocal|voice|choir', 'Singing'), ('guitar', 'Guitar'), ('piano|keyboard', 'Piano'),
        ('price|fee|payment|cost|charg|cancell|enquir|business|advertis|marketing', 'Teaching business'),
        ('software|zoom|online|app |recording|skype|technology', 'Technology'),
        ('beginner|first lesson|young|child', 'Beginners'),
        ('book|sheet music|resource|backing track', 'Resources'),
    ]:
        if re.search(pattern, title, re.I):
            return label
    return 'Teaching ideas'


def extract(source, forums):
    posts, parents, boards = {}, {}, set()
    table = ''
    csv.field_size_limit(16_000_000)
    for line in source:
        if line.startswith('CREATE TABLE '):
            if table == 'wp_posts':
                break
            table = line.split(chr(96))[1]
        if not line.startswith('('):
            continue
        if table == 'wp_postmeta':
            match = re.match(r"\(\d+, (\d+), '_bbp_reply_to', '(\d+)'\)", line)
            if match:
                parents[int(match[1])] = int(match[2])
        if table != 'wp_posts' or not re.search(r", '(forum|topic|reply)',", line[-70:]):
            continue
        # phpMyAdmin puts one tuple per line, with backslash escapes inside strings.
        row = next(csv.reader([line.rstrip()[1:-2].replace('\\r', '').replace('\\n', '\n')],
                              quotechar="'", escapechar=chr(92), skipinitialspace=True))
        if len(row) != 23 or row[20] not in ('forum', 'topic', 'reply'):
            raise ValueError('Unexpected wp_posts format')
        if row[7] not in ('publish', 'closed') or row[10]:
            continue
        if row[20] == 'forum':
            if int(row[0]) in forums:
                boards.add(int(row[0]))
        else:
            posts[int(row[0])] = row
    if boards != forums:
        raise ValueError('Missing or non-public forum')
    authors = {}
    topics = {key: int(r[17]) for key, r in posts.items() if r[20] == 'topic' and int(r[17]) in boards}
    for key in sorted(posts, key=lambda k: (k not in topics, k)):
        row = posts[key]
        topic = key if key in topics else int(row[17])
        if topic not in topics or (key != topic and row[20] != 'reply'):
            continue
        title = clean(posts[topic][5])
        body = clean_body(row[4])
        if not body:
            raise ValueError(f'Empty body on post {key}, review manually')
        author = int(row[1])
        yield dict(wp_id=key, wp_forum=topics[topic], wp_author=author,
                   author='Member ' + str(authors.setdefault(author, len(authors)+1)) if author else 'Guest',
                   topic=topic if key != topic else None, parent=parents.get(key),
                   title=title if key == topic else None, category=category(title), body=body,
                   closed=row[7] == 'closed', created_at=row[3] if not row[3].startswith('0000') else row[2])


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('dump')
    parser.add_argument('forums', nargs='+', type=int)
    args = parser.parse_args()
    with open(args.dump, encoding='utf8') as source:
        rows = list(extract(source, set(args.forums)))
    print(Counter((r['wp_forum'], 'reply' if r['topic'] else 'topic') for r in rows))
    with open('storage/app/private/forum-import.json', 'w', encoding='utf8') as output:
        json.dump(rows, output, ensure_ascii=False)
