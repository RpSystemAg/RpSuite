"""Independent decoding of bounded browser evidence. No product PASS by itself."""
import base64
import hashlib
import re
import struct
import subprocess as sp
import zlib


def require(ok, message):
    if not ok:
        raise ValueError(message)


def png_samples(raw, points):
    """Strict PNG decoder for the RGB/RGBA, noninterlaced capture format."""
    require(raw.startswith(b'\x89PNG\r\n\x1a\n') and len(raw) <= 6291456, 'invalid PNG')
    pos, header, compressed, ended = 8, None, bytearray(), False
    while pos < len(raw):
        require(pos + 12 <= len(raw), 'truncated PNG chunk')
        n, kind = struct.unpack_from('>I4s', raw, pos)
        require(n <= 6291456 and pos + n + 12 <= len(raw), 'invalid PNG chunk length')
        data = raw[pos+8:pos+8+n]
        crc = struct.unpack_from('>I', raw, pos+8+n)[0]
        require(zlib.crc32(kind + data) == crc, 'PNG CRC mismatch')
        require(header is not None or kind == b'IHDR', 'missing PNG header')
        pos += n + 12
        if kind == b'IHDR':
            require(header is None and n == 13, 'invalid IHDR')
            header = struct.unpack('>IIBBBBB', data)
        elif kind == b'IDAT':
            compressed.extend(data)
        elif kind == b'IEND':
            require(n == 0 and pos == len(raw), 'invalid IEND')
            ended = True
            break
        elif kind[:1].isupper() and kind != b'PLTE':
            raise ValueError('unsupported critical PNG chunk')
    require(ended and header is not None and compressed, 'incomplete PNG')
    width, height, depth, color, compression, filtering, interlace = header
    require(1 <= width <= 4096 and 1 <= height <= 4096 and width*height <= 8388608
            and depth == 8 and color in (2, 6) and (compression, filtering, interlace) == (0,0,0),
            'unsupported PNG layout')
    channels = 3 if color == 2 else 4
    stride = width * channels
    size = height * (stride + 1)
    decoder = zlib.decompressobj()
    try:
        pixels = decoder.decompress(bytes(compressed), size+1)
    except zlib.error as error:
        raise ValueError('invalid PNG compressed data') from error
    require(len(pixels) == size and decoder.eof and not decoder.unused_data
            and not decoder.unconsumed_tail, 'PNG decoded length mismatch')
    require(all(pixels[y*(stride+1)] < 5 for y in range(height)), 'invalid PNG filter')
    require(points and len(points) <= 16 and all(type(x) is int and type(y) is int and
            0 <= x < width and 0 <= y < height for x,y in points), 'invalid PNG sample coordinates')
    result, previous = {}, bytearray(stride)
    by_row = {}
    for x, y in points:
        by_row.setdefault(y, []).append(x)
    for y in range(max(by_row)+1):
        start = y*(stride+1)
        mode = pixels[start]
        row = bytearray(pixels[start+1:start+1+stride])
        if mode:
            for i in range(stride):
                left = row[i-channels] if i >= channels else 0
                up = previous[i]
                diagonal = previous[i-channels] if i >= channels else 0
                if mode == 1:
                    prediction = left
                elif mode == 2:
                    prediction = up
                elif mode == 3:
                    prediction = (left+up)//2
                else:
                    p = left+up-diagonal
                    a,b,c = abs(p-left),abs(p-up),abs(p-diagonal)
                    prediction = left if a<=b and a<=c else up if b<=c else diagonal
                row[i] = (row[i]+prediction)&255
        for x in by_row.get(y, []):
            i = x*channels
            require(channels == 3 or row[i+3] == 255, 'transparent PNG sample')
            result[(x,y)] = list(row[i:i+3])
        previous = row
    return [width,height], [result[(x,y)] for x,y in points]


def pdf_observation(raw, nonce):
    require(raw.startswith(b'%PDF-') and len(raw) <= 6291456 and raw.rstrip().endswith(b'%%EOF'),
            'invalid PDF evidence')
    info = sp.run(['pdfinfo', '-'], input=raw, capture_output=True, timeout=15, check=True).stdout.decode('utf-8','replace')
    text = sp.run(['pdftotext', '-layout', '-', '-'], input=raw, capture_output=True, timeout=15, check=True).stdout.decode('utf-8','replace')
    pages = [line.split(':',1)[1].strip() for line in info.splitlines() if line.startswith('Pages:')]
    require(pages == ['1'] and nonce in text and 'QA '+nonce in ' '.join(text.split())
            and 'private-'+nonce not in text, 'PDF content or page count differs')
    return {'pages': 1, 'text_sha256': hashlib.sha256(text.encode()).hexdigest()}


def verify_capture(name, case):
    job = case['original']
    screenshot = name == 'browser_screenshot'
    receipt = job['result']['artifact' if screenshot else 'pdfArtifact']
    expected_mime = 'image/png' if screenshot else 'application/pdf'
    require(re.fullmatch(r'[a-f0-9]{32}', receipt['artifact_id'])
            and receipt['task_id'] == job['job_id'].removeprefix('browser_')
            and receipt['mime_type'] == expected_mime
            and receipt['persisted'] is True and receipt['verified'] is True,
            'artifact receipt not bound to original job')
    uri = 'rpsuite://resident-evidence/' + receipt['artifact_id']
    reads = case['capture_reads']
    resource = reads['initial']
    require(set(reads) == {'initial','replay','after_restart'}
            and all(row == resource for row in reads.values())
            and resource['http'] == 200 and resource['uri'] == uri and resource['mime'] == expected_mime
            and len(resource['blob']) <= 8388608, 'artifact not durably retrievable')
    raw = base64.b64decode(resource['blob'], validate=True)
    require(0 < len(raw) <= 6291456 and len(raw) == receipt['bytes']
            and hashlib.sha256(raw).hexdigest() == receipt['sha256'], 'artifact bytes or digest differ')
    require(case['foreign_resource'] == {'http':404,'error_code':-32002,'has_result':False},
            'foreign client retrieved private artifact')
    require(job['delivery'] == [{'available':True,'uri':uri,'mime_type':expected_mime,
                                  'sha256':receipt['sha256'],'bytes':receipt['bytes']}],
            'public evidence delivery differs')
    if not screenshot:
        pdf_observation(raw, case['nonce'])
        return
    require(job['image_blocks'] == [{'mime':expected_mime,'bytes':len(raw),'sha256':receipt['sha256']}],
            'MCP image block missing or differs from stored bytes')
    before = case['before']
    nonce = case['nonce']
    patches = before['visual_patches']
    require(len(patches)==2 and len(case['reference_png']) <= 8388608, 'missing independent capture oracle')
    reference = base64.b64decode(case['reference_png'],validate=True)
    size,_ = png_samples(reference,[(0,0)])
    require(size == [receipt['width'],receipt['height']] == [job['result']['width'],job['result']['height']],
            'capture viewport dimensions differ')
    css_width,css_height = before['viewport_size']
    require(css_width>0 and css_height>0, 'missing CSS viewport')
    points,expected = [],[]
    for i,patch in enumerate(patches):
        start = 6*i
        color = [32+int(nonce[j:j+2],16)%192 for j in range(start,start+6,2)]
        require(patch['color'] == 'rgb('+', '.join(map(str,color))+')', 'fixture color differs')
        x,y,w,h = patch['rect']
        require(x>=0 and y>=0 and w>=24 and h>=24 and x+w<=css_width and y+h<=css_height,
                'fixture patch not fully visible')
        for fraction in (0.25,0.5,0.75):
            points.append((int((x+w*fraction)*size[0]/css_width),int((y+h*fraction)*size[1]/css_height)))
            expected.append(color)
    require(png_samples(reference,points) == (size,expected)
            and png_samples(raw,points) == (size,expected), 'actual capture pixels differ from independent browser')
