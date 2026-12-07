import ContractEditor from '@/Pages/Bookings/Components/ContractEditor.vue';
import { mount, flushPromises } from '@vue/test-utils';
import { describe, expect, it, beforeEach, vi } from 'vitest';

// Mock route helper
global.route = vi.fn((name, params) => `/mock-route/${name}`);

// Mock Inertia - use factory function to avoid hoisting issues
vi.mock('@inertiajs/vue3', () => ({
  router: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
    on: vi.fn(() => () => {}), // Return unsubscribe function
  },
}));

// Mock dependencies
vi.mock('jspdf-autotable', () => ({}));
vi.mock('svg2pdf.js', () => ({}));

// Import router after mocking
import { router as mockRouter } from '@inertiajs/vue3';

describe('ContractEditor', () => {
  const mockBooking = {
    id: 1,
    band_id: 1,
    contract: {
      custom_terms: [
        { title: 'Term 1', content: 'Content for term 1' },
        { title: 'Term 2', content: 'Content for term 2' }
      ]
    },
    contacts: [
      { id: 1, name: 'John Doe', email: 'john@example.com' }
    ]
  };

  const mockBand = {
    id: 1,
    name: 'Test Band'
  };

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('should render contract editor', () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            template: '<div class="wysiwyg-stub"></div>',
            props: ['initialTerms', 'booking', 'band']
          },
          SendContractPopup: {
            template: '<div class="popup-stub"></div>',
            props: ['show', 'contacts']
          }
        }
      }
    });

    expect(wrapper.exists()).toBe(true);
    expect(wrapper.find('.contract-editor').exists()).toBe(true);
  });

  it('should pass custom terms to EditableContractWYSIWYG', () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            name: 'EditableContractWYSIWYG',
            template: '<div class="wysiwyg-stub"></div>',
            props: ['initialTerms', 'booking', 'band']
          },
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    expect(wysiwyg.exists()).toBe(true);
    expect(wysiwyg.props('booking')).toEqual(mockBooking);
    expect(wysiwyg.props('band')).toEqual(mockBand);
  });

  it('should render EditableContractWYSIWYG component', () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: true,
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    expect(wysiwyg.exists()).toBe(true);
  });

  it('should render SendContractPopup component', () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: true,
          SendContractPopup: true
        }
      }
    });

    const popup = wrapper.findComponent({ name: 'SendContractPopup' });
    expect(popup.exists()).toBe(true);
  });

  it('should call router.post when save event is emitted', async () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            name: 'EditableContractWYSIWYG',
            template: '<div class="wysiwyg"></div>',
            emits: ['save']
          },
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    await wysiwyg.vm.$emit('save');

    expect(mockRouter.post).toHaveBeenCalled();
  });

  it('should navigate to download URL when generate-pdf event is emitted', async () => {
    // PDF download must be a plain browser navigation (no X-Inertia header),
    // otherwise Inertia's server middleware sees the StreamedResponse as
    // empty and 302s back to the editor instead of streaming the PDF.
    const originalLocation = window.location;
    delete window.location;
    window.location = { href: '' };

    try {
      const wrapper = mount(ContractEditor, {
        props: {
          booking: mockBooking,
          band: mockBand
        },
        global: {
          stubs: {
            EditableContractWYSIWYG: {
              name: 'EditableContractWYSIWYG',
              template: '<div class="wysiwyg"></div>',
              emits: ['generate-pdf']
            },
            SendContractPopup: true
          }
        }
      });

      const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
      await wysiwyg.vm.$emit('generate-pdf');

      expect(window.location.href).toContain('Download Booking Contract');
      expect(mockRouter.get).not.toHaveBeenCalled();
    } finally {
      window.location = originalLocation;
    }
  });

  it('should ask who signs before downloading when the booking has several contacts', async () => {
    const originalLocation = window.location;
    delete window.location;
    window.location = { href: '' };

    const booking = {
      ...mockBooking,
      contacts: [
        { id: 1, name: 'John Doe', email: 'john@example.com' },
        { id: 2, name: 'Jane Roe', email: 'jane@example.com' },
      ],
    };

    try {
      const wrapper = mount(ContractEditor, {
        props: { booking, band: mockBand },
        global: {
          stubs: {
            EditableContractWYSIWYG: {
              name: 'EditableContractWYSIWYG',
              template: '<div class="wysiwyg"></div>',
              emits: ['generate-pdf']
            },
            SendContractPopup: true,
            DownloadContractPopup: {
              name: 'DownloadContractPopup',
              template: '<div class="download-popup"></div>',
              props: ['show', 'contacts'],
              emits: ['confirm', 'update:show']
            }
          }
        }
      });

      const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
      await wysiwyg.vm.$emit('generate-pdf');

      const popup = wrapper.findComponent({ name: 'DownloadContractPopup' });
      expect(popup.props('show')).toBe(true);
      expect(popup.props('contacts')).toEqual(booking.contacts);
      expect(window.location.href).toBe('');

      await popup.vm.$emit('confirm', [2, 1]);

      expect(window.location.href).toContain('Download Booking Contract');
      expect(global.route).toHaveBeenCalledWith('Download Booking Contract', {
        band: mockBand.id,
        booking: booking.id,
        signer_ids: [2, 1],
      });
    } finally {
      window.location = originalLocation;
    }
  });

  it('should handle update:terms event', async () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            name: 'EditableContractWYSIWYG',
            template: '<div @click="$emit(\'update:terms\', { title: \'Updated\' })">Update</div>',
            emits: ['update:terms']
          },
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    await wysiwyg.trigger('click');

    // Component should handle the event without errors
    expect(wrapper.exists()).toBe(true);
  });

  it('should pass contacts to SendContractPopup', () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: true,
          SendContractPopup: {
            name: 'SendContractPopup',
            template: '<div class="popup"></div>',
            props: ['show', 'contacts']
          }
        }
      }
    });

    const popup = wrapper.findComponent({ name: 'SendContractPopup' });
    expect(popup.props('contacts')).toEqual(mockBooking.contacts);
  });

  it('should handle send-contract event', async () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            name: 'EditableContractWYSIWYG',
            template: '<div @click="$emit(\'send-contract\')">Send</div>',
            emits: ['send-contract']
          },
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    await wysiwyg.trigger('click');

    // Component should handle the event without errors
    expect(wrapper.exists()).toBe(true);
  });

  it('should call router.post when confirm event from popup is emitted', async () => {
    const wrapper = mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: true,
          SendContractPopup: {
            name: 'SendContractPopup',
            template: '<div class="popup"></div>',
            props: ['show', 'contacts'],
            emits: ['confirm']
          }
        }
      }
    });

    const popup = wrapper.findComponent({ name: 'SendContractPopup' });
    await popup.vm.$emit('confirm', mockBooking.contacts);

    expect(mockRouter.post).toHaveBeenCalled();
  });

  describe('save outcome gates send', () => {
    const mountForSend = () =>
      mount(ContractEditor, {
        props: { booking: mockBooking, band: mockBand },
        global: {
          stubs: {
            EditableContractWYSIWYG: true,
            SendContractPopup: {
              name: 'SendContractPopup',
              template: '<div class="popup"></div>',
              props: ['show', 'contacts'],
              emits: ['confirm']
            }
          }
        }
      });

    // Simulate Inertia finishing the save visit with or without success.
    const finishSaveWith = (succeeded) => {
      mockRouter.post.mockImplementationOnce((url, data, options) => {
        if (succeeded) options.onSuccess?.();
        options.onFinish?.();
      });
    };

    it('sends after the save succeeds', async () => {
      finishSaveWith(true);
      const wrapper = mountForSend();
      await wrapper.findComponent({ name: 'SendContractPopup' }).vm.$emit('confirm', { signers: [1], cc: [] });
      await flushPromises();

      expect(mockRouter.post).toHaveBeenCalledTimes(2);
      expect(mockRouter.post.mock.calls[1][0]).toContain('Send Booking Contract');
    });

    it('does not send when the save fails', async () => {
      finishSaveWith(false);
      const wrapper = mountForSend();
      await wrapper.findComponent({ name: 'SendContractPopup' }).vm.$emit('confirm', { signers: [1], cc: [] });
      await flushPromises();

      expect(mockRouter.post).toHaveBeenCalledTimes(1);
      expect(mockRouter.post.mock.calls[0][0]).toContain('Update Booking Contract');
    });
  });

  it('does not download when saving unsaved edits fails', async () => {
    const originalLocation = window.location;
    delete window.location;
    window.location = { href: '' };
    mockRouter.post.mockImplementationOnce((url, data, options) => {
      options.onFinish?.();
    });

    try {
      const wrapper = mount(ContractEditor, {
        props: { booking: mockBooking, band: mockBand },
        global: {
          stubs: {
            EditableContractWYSIWYG: {
              name: 'EditableContractWYSIWYG',
              template: '<div class="wysiwyg"></div>',
              emits: ['generate-pdf', 'update:terms']
            },
            SendContractPopup: true
          }
        }
      });

      const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
      await wysiwyg.vm.$emit('update:terms', [{ title: 'T', content: '' }]);
      await wysiwyg.vm.$emit('generate-pdf');
      await flushPromises();

      expect(mockRouter.post).toHaveBeenCalledTimes(1);
      expect(window.location.href).toBe('');
    } finally {
      window.location = originalLocation;
    }
  });

  it('should setup navigation guard', () => {
    mount(ContractEditor, {
      props: {
        booking: mockBooking,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: true,
          SendContractPopup: true
        }
      }
    });

    expect(mockRouter.on).toHaveBeenCalledWith('before', expect.any(Function));
  });

  it('should use default terms when no custom terms exist', () => {
    const bookingWithoutTerms = {
      ...mockBooking,
      contract: null
    };

    const wrapper = mount(ContractEditor, {
      props: {
        booking: bookingWithoutTerms,
        band: mockBand
      },
      global: {
        stubs: {
          EditableContractWYSIWYG: {
            name: 'EditableContractWYSIWYG',
            template: '<div></div>',
            props: ['initialTerms', 'booking', 'band']
          },
          SendContractPopup: true
        }
      }
    });

    const wysiwyg = wrapper.findComponent({ name: 'EditableContractWYSIWYG' });
    expect(wysiwyg.props('initialTerms')).toBeDefined();
    expect(Array.isArray(wysiwyg.props('initialTerms'))).toBe(true);
  });
});
