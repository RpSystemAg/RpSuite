"""Bounded read-only document worker. No macros, network fetch, writes or formula evaluation."""
from __future__ import annotations

import hashlib
import io
import json
import math
import sys
import zipfile
from datetime import date, datetime, time, timedelta
from pathlib import PurePosixPath

MAX_INPUT = 32 * 1024 * 1024
MAX_EXPANDED = 64 * 1024 * 1024
MAX_OUTPUT = 44000
W = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'


def bounded_int(value, name, minimum, maximum):
    if type(value) is not int or not minimum <= value <= maximum:
        raise ValueError('document_invalid_' + name)
    return value


def zip_preflight(raw):
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        entries = archive.infolist()
        if len(entries) > 2048 or sum(e.file_size for e in entries) > MAX_EXPANDED:
            raise ValueError('document_archive_budget_exceeded')
        names = set()
        for e in entries:
            p = PurePosixPath(e.filename)
            if (e.filename.casefold() in names or p.is_absolute() or '..' in p.parts
                    or '\\' in e.filename or ':' in e.filename or e.flag_bits & 1
                    or e.file_size > 16 * 1024 * 1024):
                raise ValueError('document_archive_entry_invalid')
            names.add(e.filename.casefold())
        if '[content_types].xml' not in names:
            raise ValueError('document_not_ooxml')
        # All XML parsers used below must refuse DTD and entities before loading.
        from defusedxml.ElementTree import fromstring
        for e in entries:
            if e.filename.lower().endswith(('.xml', '.rels')):
                fromstring(archive.read(e), forbid_dtd=True, forbid_entities=True, forbid_external=True)


def text_window(text, offset, limit):
    if offset > len(text):
        raise ValueError('document_offset_out_of_range')
    end = min(len(text), offset + limit)
    return {'text': text[offset:end], 'text_offset': offset, 'text_chars': len(text),
            'next_text_offset': end if end < len(text) else None}


def pdf(raw, args):
    from pypdf import PdfReader
    reader = PdfReader(io.BytesIO(raw), strict=True)
    if reader.is_encrypted:
        raise ValueError('document_encrypted_pdf_unsupported')
    pages = len(reader.pages)
    if pages > 10000:
        raise ValueError('document_page_budget_exceeded')
    page = bounded_int(args.get('offset', 0), 'offset', 0, 10000)
    if page >= pages:
        if page == pages and args.get('text_offset', 0) == 0:
            return {'kind': 'pdf', 'page_count': pages, 'offset': page, 'complete': True,
                    'text': '', 'next_offset': None, 'next_text_offset': None}
        raise ValueError('document_offset_out_of_range')
    text = reader.pages[page].extract_text() or ''
    window = text_window(text, bounded_int(args.get('text_offset', 0), 'text_offset', 0, 100000000),
                         bounded_int(args.get('limit', 6000), 'limit', 1, 6000))
    more = window['next_text_offset'] is not None
    following = page if more else page + 1 if page + 1 < pages else None
    return {'kind': 'pdf', 'page_count': pages, 'offset': page, 'page_number': page + 1,
            **window, 'next_offset': following, 'complete': following is None,
            'text_layer_present': bool(text.strip()), 'ocr_performed': False,
            'coverage': 'page_text_layer_only'}


def paragraph_text(node):
    # Avoid counting nested paragraphs twice (e.g. text boxes).
    chunks = []
    def visit(element):
        for child in element:
            if child.tag in (W+'del', W+'p'):
                continue
            if child.tag == W+'t':
                chunks.append(child.text or '')
            elif child.tag == W+'tab':
                chunks.append('\t')
            elif child.tag in (W+'br', W+'cr'):
                chunks.append('\n')
            else:
                visit(child)
    visit(node)
    return ''.join(chunks)


def docx(raw, args):
    from defusedxml.ElementTree import fromstring
    zip_preflight(raw)
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        root = fromstring(archive.read('word/document.xml'), forbid_dtd=True)
    body = root.find(W+'body')
    if body is None:
        raise ValueError('document_docx_body_missing')
    def paragraphs_in(node):
        for child in node:
            if child.tag == W+'del':
                continue
            if child.tag == W+'p':
                yield paragraph_text(child)
            yield from paragraphs_in(child)
    paragraphs = list(paragraphs_in(body))
    text = '\n'.join(paragraphs)
    offset = bounded_int(args.get('offset', 0), 'offset', 0, 100000000)
    if args.get('text_offset', 0):
        raise ValueError('document_docx_uses_offset')
    window = text_window(text, offset, bounded_int(args.get('limit', 6000), 'limit', 1, 6000))
    next_offset = window.pop('next_text_offset')
    return {'kind': 'docx', 'paragraph_count': len(paragraphs),
            'table_count': sum(1 for _ in body.iter(W+'tbl')), **window, 'offset': offset,
            'next_offset': next_offset, 'complete': next_offset is None,
            'coverage': 'main_document_paragraphs_including_table_cells',
            'headers_footers_comments_rendering_included': False}


def cell_value(value):
    if value is None or type(value) in (str, bool, int):
        return value
    if isinstance(value, float):
        if not math.isfinite(value):
            raise ValueError('document_nonfinite_cell')
        return value
    if isinstance(value, (date, datetime, time)):
        return {'type': type(value).__name__, 'iso': value.isoformat()}
    if isinstance(value, timedelta):
        return {'type': 'timedelta', 'seconds': value.total_seconds()}
    from openpyxl.worksheet.formula import ArrayFormula, DataTableFormula
    if isinstance(value, (ArrayFormula, DataTableFormula)):
        return {'type': type(value).__name__, 'fields': dict(value), 'text': getattr(value,'text',None)}
    raise ValueError('document_unsupported_cell_type')


def xlsx(raw, args):
    zip_preflight(raw)
    from openpyxl import load_workbook
    # No external links, VBA, formulas evaluated or remote data fetched.
    cached = args.get('data_only', False)
    if type(cached) is not bool:
        raise ValueError('document_invalid_data_only')
    book = load_workbook(io.BytesIO(raw), read_only=True, data_only=cached, keep_links=False)
    try:
        if not book.sheetnames:
            raise ValueError('document_workbook_has_no_sheets')
        sheet_name = args.get('sheet', book.sheetnames[0])
        if not isinstance(sheet_name, str) or sheet_name not in book.sheetnames:
            raise ValueError('document_sheet_not_found')
        sheet = book[sheet_name]
        if not hasattr(sheet, 'iter_rows'):
            raise ValueError('document_worksheet_required')
        offset = bounded_int(args.get('offset', 0), 'offset', 0, 1048575)
        limit = bounded_int(args.get('limit', 10), 'limit', 1, 50)
        col = bounded_int(args.get('column_start', 0), 'column_start', 0, 16383)
        cols = bounded_int(args.get('column_limit', 10), 'column_limit', 1, 50)
        if args.get('text_offset', 0):
            raise ValueError('document_xlsx_uses_row_offset')
        dimensions = [sheet.max_row, sheet.max_column]
        # Dimensions can be stale or malicious. They are advisory only.
        sheet.reset_dimensions()
        rows = []
        end = min(1048576, offset + limit + 1)
        for row in sheet.iter_rows(min_row=offset+1, max_row=end, min_col=col+1,
                                   max_col=min(16384,col+cols)):
            rows.append([{'value': cell_value(c.value), 'type': c.data_type} for c in row])
        # The extra row is a lookahead, and dimensions are not trusted.
        # Completion is for the selected sheet/column range only.
        has_more = len(rows) > limit
        rows = rows[:limit]
        following = offset + len(rows) if has_more else None
        return {'kind':'xlsx','sheet':sheet_name,'sheet_count':len(book.sheetnames),
                'sheet_names':book.sheetnames[:128], 'sheet_names_truncated':len(book.sheetnames)>128,
                'declared_dimensions':dimensions,'offset':offset,'column_start':col,
                'column_count':min(cols,16384-col),'rows':rows,'next_offset':following,
                'complete':not has_more,'coverage':'selected_sheet_column_window',
                'formula_mode':'cached_values_not_recalculated' if cached else 'formulas_not_evaluated'}
    finally:
        book.close()


def read_document(raw, args):
    if len(raw) > MAX_INPUT:
        raise ValueError('document_input_budget_exceeded')
    kind = args['kind']
    result = {'pdf':pdf,'docx':docx,'xlsx':xlsx}[kind](raw,args)
    return {**result, 'size':len(raw), 'sha256':hashlib.sha256(raw).hexdigest()}


def main():
    # The parent passes one bounded JSON argument and a byte snapshot via stdin.
    try:
        args=json.loads(sys.argv[1])
        raw=sys.stdin.buffer.read(MAX_INPUT+1)
        result=read_document(raw,args)
        payload=json.dumps(result,ensure_ascii=False,allow_nan=False).encode('utf-8')
        if len(payload)>MAX_OUTPUT:
            raise ValueError('document_output_budget_exceeded_use_smaller_window')
    except Exception as error:
        # Never leak arbitrary parser diagnostics or path/credential content.
        code=str(error) if isinstance(error,ValueError) and str(error).startswith('document_') else 'document_parse_failed'
        payload=json.dumps({'error':code,'error_type':type(error).__name__}).encode('utf-8')
    sys.stdout.buffer.write(payload)


if __name__=='__main__':
    main()
