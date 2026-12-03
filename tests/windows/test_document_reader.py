from pathlib import Path
import hashlib
import tempfile
import unittest
import zipfile

from rp_local_agent.analysis_provider import AnalysisProvider
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy, PathPolicyError


def pdf_fixture():
    # A two-page PDF with an actual text stream on page 1 and a blank page 2.
    stream = b'BT /F1 12 Tf 72 720 Td (Fixture PDF) Tj ET'
    objects = [
        b'<< /Type /Catalog /Pages 2 0 R >>',
        b'<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
        b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 6 0 R >>',
        b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << >> >>',
        b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        b'<< /Length '+str(len(stream)).encode()+b' >>\nstream\n'+stream+b'\nendstream',
    ]
    raw=bytearray(b'%PDF-1.4\n')
    offsets=[0]
    for i, obj in enumerate(objects,1):
        offsets.append(len(raw))
        raw.extend(str(i).encode()+b' 0 obj\n'+obj+b'\nendobj\n')
    xref=len(raw)
    raw.extend(f'xref\n0 {len(offsets)}\n0000000000 65535 f \n'.encode())
    for offset in offsets[1:]:
        raw.extend(f'{offset:010d} 00000 n \n'.encode())
    raw.extend(f'trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n'.encode())
    return bytes(raw)


def docx_fixture(path, xml=None):
    if xml is None:
        xml = '''<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>
<w:p><w:r><w:t>caff&#232;</w:t><w:tab/><w:t>test</w:t></w:r></w:p>
<w:tbl><w:tr><w:tc><w:p><w:r><w:t>cell A</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
<w:del><w:p><w:r><w:t>deleted</w:t></w:r></w:p></w:del>
</w:body></w:document>'''
    with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
        z.writestr('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>')
        z.writestr('word/document.xml',xml)


class DocumentReaderTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root=Path(self.temp.name)
        self.fs=FilesystemProvider(RootPolicy([self.root]))
        self.analysis=AnalysisProvider(self.fs)
        self.dispatcher=Dispatcher(self.fs,None,None,None,analysis=self.analysis)

    def read(self,path,**options):
        return self.dispatcher.execute('local.analysis.file',{'path':str(path),**options})

    def test_pdf_text_and_blank_page_with_exact_continuation(self):
        path=self.root/'fixture.pdf'
        raw=pdf_fixture()
        path.write_bytes(raw)
        output=[]
        offset=0
        text_offset=0
        digest=hashlib.sha256(raw).hexdigest()
        while offset is not None:
            result=self.read(path,offset=offset,text_offset=text_offset,limit=4,expected_sha256=digest)
            self.assertEqual(result['sha256'],digest)
            self.assertEqual(result['page_count'],2)
            if result.get('page_number')==1:
                output.append(result['text'])
            else:
                self.assertFalse(result['text_layer_present'])
                self.assertFalse(result['ocr_performed'])
            offset=result['next_offset']
            text_offset=result['next_text_offset'] or 0
        self.assertIn('Fixture PDF',''.join(output))
        self.assertEqual(path.read_bytes(),raw)

    def test_docx_preserves_unicode_tables_and_excludes_deleted_text(self):
        path=self.root/'fixture.docx'
        docx_fixture(path)
        out=[]
        offset=0
        while offset is not None:
            result=self.read(path,offset=offset,limit=4)
            self.assertEqual(result['paragraph_count'],2)
            self.assertEqual(result['table_count'],1)
            out.append(result['text'])
            offset=result['next_offset']
        self.assertEqual(''.join(out),'caff\u00e8\ttest\ncell A')
        self.assertFalse(result['headers_footers_comments_rendering_included'])

    def test_xlsx_preserves_types_formulas_and_paginates_selected_columns(self):
        from openpyxl import Workbook
        from datetime import date
        book=Workbook()
        sheet=book.active
        sheet.title='Data'
        sheet.append(['number','formula','date'])
        sheet.append([12,'=A2*2',date(2026,12,3)])
        sheet.append([False,None,'last'])
        book.create_sheet('Other')
        path=self.root/'fixture.xlsx'
        book.save(path)
        book.close()
        first=self.read(path,sheet='Data',limit=2,column_limit=3)
        self.assertEqual(first['sheet_names'],['Data','Other'])
        self.assertEqual(first['next_offset'],2)
        self.assertEqual(first['rows'][1][0]['value'],12)
        self.assertEqual(first['rows'][1][1],{'type':'f','value':'=A2*2'})
        self.assertIn('2026-12-03',first['rows'][1][2]['value']['iso'])
        second=self.read(path,sheet='Data',offset=2,limit=2,column_limit=3,expected_sha256=first['sha256'])
        self.assertIs(second['rows'][0][0]['value'],False)
        self.assertEqual(second['rows'][0][2]['value'],'last')
        self.assertTrue(second['complete'])
        self.assertIsNone(second['next_offset'])
        cached=self.read(path,sheet='Data',offset=1,limit=1,column_start=1,column_limit=1,data_only=True)
        self.assertEqual(cached['formula_mode'],'cached_values_not_recalculated')
        self.assertIsNone(cached['rows'][0][0]['value'])

    def test_snapshot_mismatch_and_bad_path(self):
        path=self.root/'fixture.pdf'
        path.write_bytes(pdf_fixture())
        with self.assertRaisesRegex(ValueError,'document_snapshot_changed'):
            self.read(path,expected_sha256='0'*64)
        with self.assertRaisesRegex(ValueError,'analysis_file_too_large'):
            self.read(path,max_bytes=1)
        with self.assertRaises(PathPolicyError):
            self.read(self.root.parent/'outside.pdf')

    def test_archive_dtd_and_invalid_document_are_rejected(self):
        path=self.root/'invalid.docx'
        docx_fixture(path,'<!DOCTYPE x [<!ENTITY z "bad">]><x>&z;</x>')
        with self.assertRaisesRegex(ValueError,'document_parse_failed'):
            self.read(path)
        path=self.root/'bad.pdf'
        path.write_bytes(b'not a PDF')
        with self.assertRaisesRegex(ValueError,'document_parse_failed'):
            self.read(path)
        self.assertEqual(self.dispatcher.mutation_class('local.analysis.file'),'read_only')

    def test_legacy_unsupported_formats_are_not_silently_text(self):
        path=self.root/'fixture.xls'
        path.write_bytes(b'binary')
        with self.assertRaisesRegex(ValueError,'analysis_unsupported_document_format'):
            self.read(path)

    def test_invalid_option_and_offset_are_rejected(self):
        path=self.root/'fixture.pdf'
        path.write_bytes(pdf_fixture())
        with self.assertRaisesRegex(ValueError,'document_invalid_limit'):
            self.read(path,limit=0)
        with self.assertRaisesRegex(ValueError,'document_offset_out_of_range'):
            self.read(path,offset=3)
