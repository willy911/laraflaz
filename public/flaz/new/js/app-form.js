function reset_button(value = 0) {
    if (value == 0) {
        $('button[type="submit"]').attr('disabled', 'true');
        $('button[type="submit"]').text('');
        $('button[type="submit"]').append('<span class=\"spinner-grow spinner-grow-sm mb-1\"></span> Mohon tunggu...');
        $('button[type="reset"]').hide();
    } else {
        $('button[type="submit"]').removeAttr('disabled');
        $('button[type="submit"]').removeAttr('span');
        $('button[type="submit"]').text('');
        $('button[type="submit"]').append('<i class=\"fa fa-check\"></i> Submit');
        $('button[type="reset"]').show();
    }
}
$(function() {
    // $(".dropify").dropify({
    //     messages: {
    //         default: "Seret atau jatuhkan file disini atau klik",
    //         replace: "Seret atau jatuhkan atau klik untuk menggantikan",
    //         remove: 'Hapus',
    //         error: "Ooops, terjadi kesalahan."
    //     },
    //     error: {
    //         fileSize: "Ukuran File terlalu besar (Maksimal 10MB)."
    //     }
    // });
    $("#main-form").on('submit', function(e) {
        e.preventDefault();
        $.ajax({
            url: $(this).attr('action'),
            method: $(this).attr('method'),
            data: new FormData(this),
            processData: false,
            dataType: 'json',
            contentType: false,
            beforeSend: function() {
                reset_button(0);
                $(document).find('input').removeClass('is-invalid');
                $(document).find('select').removeClass('is-invalid');
                $(document).find('textarea').removeClass('is-invalid');
                $(document).find('b.text-danger').text('');
                
            },
            success: function(data) {
                reset_button(1);
                if (data.result == false) {
                    if (data.type == 'form-validation') {
                        $.each(data.msg, function(key, val) {
                            $("input[name=" + key + "]").addClass('is-invalid').focus();
                            $("select[name=" + key + "]").addClass('is-invalid').focus();
                            $("textarea[name=" + key + "]").addClass('is-invalid').focus();
                            $('b.' + key +'-invalid').html(val)
                        });
                    }
                    if (data.type == 'alert') {
                        swal.fire("Gagal!", data.msg, "error");
                    }
                } else {
                    reset_button(1);
                    $("#modal-form").modal('hide');
                    if (!data.redirect_url) {
                        swal.fire("Berhasil!", data.msg, "success").then(function() {
                            window.location = '';
                        });
                    } else {
                        swal.fire("Berhasil!", data.msg, "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
                }
            },
            error:function() {
                reset_button(1);
                $(document).find('b.text-danger').text('');
                $(document).find('input').removeClass('is-invalid');
                $(document).find('select').removeClass('is-invalid');
                $(document).find('textarea').removeClass('is-invalid');
                swal.fire("Gagal!", "Terjadi kesalahan.", "error");
            },
        });
    });
});
function modal(type, title = 'Data', url) {
    if (type == 'add') {
        $('#modal-title').html('<i class="fa fa-plus-square"></i> Tambah ' + title );
    } else if (type == 'send') {
        $('#modal-title').html('<i class="fa fa-plus-square"></i> Kirim ' + title );
    } else if (type == 'edit') {
        $('#modal-title').html('<i class="fa fa-edit"></i> Edit ' + title );
    } else if (type == 'reply') {
        $('#modal-title').html('<i class="fa fa-edit"></i> Balas ' + title );
    } else if (type == 'delete') {
        $('#modal-title').html('<i class="fa fa-trash"></i> Delete ' + title );
    } else if (type == 'detail') {
        $('#modal-title').html('<i class="fa fa-search"></i> Detail ' + title );
    } else if (type == 'filter') {
        $('#modal-title').html('<i class="fa fa-filter"></i> Filter ' + title );
    } else if (type == 'confirm') {
        $('#modal-title').html('<i class="fa fa-check"></i> Confirm ' + title );
    } else {
        $('#modal-title').html('Empty');
    }
    if (type == 'add' || type == 'edit' || type == 'reply' || type == 'send') {
        $('#modal-footer').addClass('hidden');
    } else {
        $('#modal-footer').removeClass('hidden');
    }
    $.ajax({
        type: "GET",
        url: url,
        beforeSend: function() {
            swal.fire({
                title: 'Mohon tunggu...',
                didOpen: function () {
                  swal.showLoading()
                }
            })
            $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
        },
        success: function(result) {
            $('#modal-form').modal({backdrop: 'static', keyboard: false});
            $('#modal-form').modal('show');
            $('#modal-detail-body').html(result);
            swal.close();
        },
        error: function() {
            $('#modal-form').modal('hide');
            swal.fire("Gagal!", "Terjadi kesalahan.", "error");
        }
    });
    $('#modal-detail').modal();
}
$('.select2').select2();
if($("#tinymce").length > 0) {
    tinymce.init({
        selector: "textarea#tinymce",
        theme: "modern",
        height: 250,
        plugins: [
            "advlist autolink link image lists charmap print preview hr anchor pagebreak spellchecker",
            "searchreplace wordcount visualblocks visualchars code fullscreen insertdatetime media nonbreaking",
            "save table contextmenu directionality emoticons template paste textcolor"
        ],
        toolbar: "insertfile undo redo | styleselect | bold italic | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | l      ink image | print preview media fullpage | forecolor backcolor emoticons",
        image_title: true,
		automatic_uploads: true,
		file_picker_types: 'image',
		file_picker_callback: function (cb, value, meta) {
			var input = document.createElement('input');
			input.setAttribute('type', 'file');
			input.setAttribute('accept', 'image/*');
			input.onchange = function () {
				var file = this.files[0];
				var reader = new FileReader();
				reader.onload = function () {
					var id = 'blobid' + (new Date()).getTime();
					var blobCache = tinymce.activeEditor.editorUpload.blobCache;
					var base64 = reader.result.split(',')[1];
					var blobInfo = blobCache.create(id, file, base64);
					blobCache.add(blobInfo);
					cb(blobInfo.blobUri(), {
						title: file.name
					});
				};
				reader.readAsDataURL(file);
			};
			input.click();
		},
        style_formats: [
            {title: 'Bold text', inline: 'b'},
            {title: 'Red text', inline: 'span', styles: {color: '#ff0000'}},
            {title: 'Red header', block: 'h1', styles: {color: '#ff0000'}},
            {title: 'Example 1', inline: 'span', classes: 'example1'},
            {title: 'Example 2', inline: 'span', classes: 'example2'},
            {title: 'Table styles'},
            {title: 'Table row 1', selector: 'tr', classes: 'tablerow1'}
        ]
    });
}
function copy(id) {
    var copyText = document.getElementById(id);
    copyText.select();
    copyText.setSelectionRange(0, 99999); /* For mobile devices */
    document.execCommand("copy");
    swal.fire("Disalin!", "'" + copyText.value + "'.", "success");
}
function info(data) {
    swal.fire("Informasi!", data, "info");
}
function deleteData(elt, id, title, url, info = '') {
    swal.fire({
        title: "Apakah anda yakin?",
        html: 'Hapus Permanen <b style="font-weight: bold;">' + title + '</b>?' + info ,
        icon: "warning",
        showCancelButton: !0,
        confirmButtonText: "Ya, Hapus!",
        cancelButtonText: "Tidak, Batalkan!",
        confirmButtonClass: "btn btn-success",
        cancelButtonClass: "btn btn-danger",
    }).then(result => {
        if (result.value) {
            $.ajax({
                url: url,
                type: 'GET',
                beforeSend: function() {
                    swal.fire({
                        title: 'Mohon Tunggu...',
                        didOpen: function () {
                          swal.showLoading()
                        },
                        allowOutsideClick: () => !Swal.isLoading()
                    })
                    $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
                },
                error: function() {
                    swal.fire("Gagal", "Terjadi kesalahan.", "error");
                },
                success: function(data) {
                    if (data.result == false) {
                        swal.fire("Gagal", "Terjadi kesalahan.", "error");
                    } else {
                        swal.fire("Berhasil!", '<b style="font-weight: bold;">' + title + '</b> berhasil dihapus.', "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
                }
            });
        } else {
            swal.fire("Dibatalkan", "Hapus data dibatalkan.", "error");
        }
    });
}
function emptyData(elt, title, url, info = '') {
    swal.fire({
        title: "Apakah anda yakin?",
        html: 'Hapus Permanen <b style="font-weight: bold;">' + title + '</b>?' + info ,
        icon: "warning",
        showCancelButton: !0,
        confirmButtonText: "Ya, Hapus!",
        cancelButtonText: "Tidak, Batalkan!",
        confirmButtonClass: "btn btn-success",
        cancelButtonClass: "btn btn-danger",
    }).then(result => {
        if (result.value) {
            $.ajax({
                url: url,
                type: 'GET',
                beforeSend: function() {
                    swal.fire({
                        title: 'Mohon Tunggu...',
                        didOpen: function () {
                          swal.showLoading()
                        },
                        allowOutsideClick: () => !Swal.isLoading()
                    })
                    $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
                },
                error: function() {
                    swal.fire("Gagal", "Terjadi kesalahan.", "error");
                },
                success: function(data) {
                    if (data.result == false) {
                        swal.fire("Gagal", "Terjadi kesalahan.", "error");
                    } else {
                        swal.fire("Berhasil!", '<b style="font-weight: bold;">' + title + '</b> berhasil dihapus.', "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
                }
            });
        } else {
            swal.fire("Dibatalkan", "Hapus data dibatalkan.", "error");
        }
    });
}
function activeData(elt, title, url, info = '') {
    swal.fire({
        title: "Apakah anda yakin?",
        html: 'Aktifkan <b style="font-weight: bold;">' + title + '</b>?' + info ,
        icon: "warning",
        showCancelButton: !0,
        confirmButtonText: "Ya, Aktifkan!",
        cancelButtonText: "Tidak, Batalkan!",
        confirmButtonClass: "btn btn-success",
        cancelButtonClass: "btn btn-danger",
    }).then(result => {
        if (result.value) {
            $.ajax({
                url: url,
                type: 'GET',
                beforeSend: function() {
                    swal.fire({
                        title: 'Mohon Tunggu...',
                        didOpen: function () {
                          swal.showLoading()
                        },
                        allowOutsideClick: () => !Swal.isLoading()
                    })
                    $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
                },
                error: function() {
                    swal.fire("Gagal", "Terjadi kesalahan.", "error");
                },
                success: function(data) {
                    if (data.result == false) {
                        swal.fire("Gagal", "Terjadi kesalahan.", "error");
                    } else {
                        swal.fire("Berhasil!", '<b style="font-weight: bold;">' + title + '</b> berhasil diaktifkan.', "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
                }
            });
        } else {
            swal.fire("Dibatalkan", "Hapus data diaktifkan.", "error");
        }
    });
}
function nonactiveData(elt, title, url, info = '') {
    swal.fire({
        title: "Apakah anda yakin?",
        html: 'Nonaktikan <b style="font-weight: bold;">' + title + '</b>?' + info ,
        icon: "warning",
        showCancelButton: !0,
        confirmButtonText: "Ya, Nonaktifkan!",
        cancelButtonText: "Tidak, Batalkan!",
        confirmButtonClass: "btn btn-success",
        cancelButtonClass: "btn btn-danger",
    }).then(result => {
        if (result.value) {
            $.ajax({
                url: url,
                type: 'GET',
                beforeSend: function() {
                    swal.fire({
                        title: 'Mohon Tunggu...',
                        didOpen: function () {
                          swal.showLoading()
                        },
                        allowOutsideClick: () => !Swal.isLoading()
                    })
                    $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
                },
                error: function() {
                    swal.fire("Gagal", "Terjadi kesalahan.", "error");
                },
                success: function(data) {
                    if (data.result == false) {
                        swal.fire("Gagal", "Terjadi kesalahan.", "error");
                    } else {
                        swal.fire("Berhasil!", '<b style="font-weight: bold;">' + title + '</b> berhasil dinonaktifkan.', "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
                }
            });
        } else {
            swal.fire("Dibatalkan", "Nonaktif data dibatalkan.", "error");
        }
    });
}
function switchStatus(elt, id, url) {
    $.ajax({
        url: url,
        type: 'GET',
        beforeSend: function() {
            swal.fire({
                title: 'Mohon Tunggu...',
                didOpen: function () {
                  swal.showLoading()
                },
                allowOutsideClick: () => !Swal.isLoading()
            })
        },
        error: function() {
            swal.fire("Gagal!", 'Terjadi kesalahan !.', "error");
        },
        success: function(data) {
            if (data.result == false) {
                swal.fire("Gagal!", 'Terjadi kesalahan !.', "error");
            } else {
                swal.fire("Berhasil!", data.msg, "success").then(function() {
                    window.location = data.redirect_url;
                });
                if ($(elt).attr('value') == '1') {
                    $("label[for="+$(elt).attr('id')+"]").text('Aktif');
                } else {
                    $("label[for="+$(elt).attr('id')+"]").text('Nonaktif');
                }
            }
        }
    });
}
function switchVerif(elt, id, url) {
    $.ajax({
        url: url,
        type: 'GET',
        beforeSend: function() {
            swal.fire({
                title: 'Mohon Tunggu...',
                didOpen: function () {
                  swal.showLoading()
                },
                allowOutsideClick: () => !Swal.isLoading()
            })
        },
        error: function() {
            swal.fire("Gagal!", 'Terjadi kesalahan !.', "error");
        },
        success: function(data) {
            if (data.result == false) {
                swal.fire("Gagal!", 'Terjadi kesalahan !.', "error");
            } else {
                swal.fire("Berhasil!", data.msg, "success").then(function() {
                    window.location = data.redirect_url;
                });
                if ($(elt).attr('value') == '1') {
                    $("label[for="+$(elt).attr('id')+"]").html('<i class=\"fa fa-close fa-fw\">');
                } else {
                    $("label[for="+$(elt).attr('id')+"]").html('<i class=\"fa fa-success fa-fw\">');
                }
            }
        }
    });
}
